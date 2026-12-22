<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit\Issues;

use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Tasks\Plans\TrackEditEntry;
use App\Tasks\Plans\TrackSpecFactory;
use App\Tasks\Plans\TrackTitleEdit;
use App\Tasks\TrackEdit\Issues\TrackIssue;
use App\Tasks\TrackEdit\Issues\TrackIssueCode;
use App\Tasks\TrackEdit\Issues\TrackIssueRef;
use App\Tasks\TrackEdit\Issues\TrackMetadataIssueEvaluator;
use App\Tasks\TrackEdit\Issues\TrackOutputProjection;
use App\Tasks\TrackEdit\Issues\TrackOutputProjectionFactory;
use App\Tasks\TrackEdit\Issues\TrackSelectionGroups;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackFileSnapshot;
use App\Tasks\TrackEdit\TrackFlagEdit;
use App\Tasks\TrackEdit\TrackFlagState;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use App\Tasks\TrackEdit\TrackRoleDetector;
use App\Tasks\TrackEdit\TrackSnapshot;
use App\Tasks\TrackEdit\TrackSnapshotFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TrackMetadataIssueEvaluatorTest extends TestCase
{
    public function testLayoutsNormalizeWhitespaceAndIncludeUnspecifiedAlternatives(): void
    {
        $first = $this->track(1, StreamKind::Audio, default: true, channels: 6, layout: '  L   R  ');
        $same = $this->track(2, StreamKind::Audio, default: true, channels: 6, layout: 'l r');
        $different = $this->track(3, StreamKind::Audio, default: true, channels: 6, layout: 'L C R');
        $unspecified = $this->track(4, StreamKind::Audio, default: true, channels: 6);
        $groups = new TrackSelectionGroups(new TrackLanguageNormalizer(new LanguageUtils()), new TrackRoleDetector());
        self::assertSame([[$first, $same, $unspecified], [$different, $unspecified]], $groups->defaults([$first, $same, $different, $unspecified]));
        self::assertSame([], $groups->defaults([$first, $different]));
    }

    /** @return iterable<string,array{?int,int,string,string,string,string,int}> */
    public static function counts(): iterable
    {
        yield 'boundary' => [600, 1200, 'en', 'en', 'UTF-8', 'UTF-8', 0];
        yield 'above boundary' => [601, 1200, 'en', 'en', 'UTF-8', 'UTF-8', 1];
        yield 'above reference' => [1500, 1200, 'en', 'en', 'UTF-8', 'UTF-8', 1];
        yield 'small subject' => [40, 100, 'en', 'en', 'UTF-8', 'UTF-8', 0];
        yield 'small reference' => [60, 80, 'en', 'en', 'UTF-8', 'UTF-8', 0];
        yield 'typesetting' => [2200, 2500, 'en', 'en', 'ASS', 'ASS', 0];
        yield 'SSA' => [2200, 2500, 'en', 'en', 'SSA', 'SSA', 0];
        yield 'different format' => [601, 1200, 'en', 'en', 'UTF-8', 'PGS', 0];
        yield 'different language' => [601, 1200, 'en', 'es', 'UTF-8', 'UTF-8', 0];
        yield 'different region' => [601, 1200, 'en-GB', 'en-US', 'UTF-8', 'UTF-8', 0];
        yield 'region unspecified' => [601, 1200, 'en', 'en-US', 'UTF-8', 'UTF-8', 0];
        yield 'different script' => [601, 1200, 'zh-Hans', 'zh-Hant', 'UTF-8', 'UTF-8', 0];
        yield 'equivalent ISO' => [601, 1200, 'eng', 'English', 'UTF-8', 'UTF-8', 1];
        yield 'zero' => [0, 1200, 'en', 'en', 'UTF-8', 'UTF-8', 0];
        yield 'null' => [null, 1200, 'en', 'en', 'UTF-8', 'UTF-8', 0];
        yield 'unknown language' => [601, 1200, 'und', 'und', 'UTF-8', 'UTF-8', 0];
    }

    #[DataProvider('counts')]
    public function testForcedRatioEvidence(?int $count, int $referenceCount, string $language, string $referenceLanguage, string $format, string $referenceFormat, int $expected): void
    {
        $subject = $this->track(2, language: $language, format: $format, count: $count, forced: true);
        $reference = $this->track(3, language: $referenceLanguage, format: $referenceFormat, count: $referenceCount);
        $issues = $this->find(TrackIssueCode::ForcedCueRatio, $this->evaluate([$subject, $reference]));
        self::assertCount($expected, $issues);
        if ($expected === 1) {
            self::assertSame($count / $referenceCount, $issues[0]->evidence->facts['ratio']);
            self::assertSame('warning', $issues[0]->code->severity()->value);
            self::assertSame('none', $issues[0]->code->blocking()->value);
        }
    }

    public function testLargestReferenceAndStableTie(): void
    {
        $issues = $this->evaluate([
            $this->track(2, count: 1100, forced: true), $this->track(4, count: 1000),
            $this->track(5, count: 2000), $this->track(6, count: 2000),
        ]);
        $ratio = $this->find(TrackIssueCode::ForcedCueRatio, $issues)[0];
        self::assertSame(2000, $ratio->evidence->facts['reference_count']);
        self::assertSame(5, $ratio->evidence->references[0]->order);
    }

    public function testSparseCountAndTrustedPlaceholderExclusion(): void
    {
        $subject = $this->track(2, count: 100, title: 'Blank');
        $reference = $this->track(3, count: 1000);
        self::assertCount(1, $this->find(TrackIssueCode::SparseFullSubtitle, $this->evaluate([$subject, $reference])));
        self::assertSame([], $this->find(
            TrackIssueCode::SparseFullSubtitle,
            $this->evaluate([$subject, $reference], placeholders: [TrackIssueRef::fromSnapshot($subject)->identity()]),
        ));
    }

    /** @return iterable<string,array{string,?bool,?bool,?bool,int}> */
    public static function titleConflicts(): iterable
    {
        yield 'forced off' => ['Forced', false, null, null, 1];
        yield 'signs off' => ['Signs', false, null, null, 1];
        yield 'dialogue and signs off' => ['Dialogue & Signs', false, null, null, 0];
        yield 'full forced' => ['Full', true, null, null, 1];
        yield 'dialogue signs forced' => ['Dialogue & Signs', true, null, null, 1];
        yield 'generic dialogue title' => ['Dialogue sample from commentary', true, null, null, 0];
        yield 'unknown flag' => ['Forced', null, null, null, 0];
        yield 'generic SDH flag' => ['English', false, null, true, 0];
        yield 'SDH off' => ['English [SDH]', false, null, false, 1];
        yield 'commentary off' => ['Commentary', false, false, null, 1];
        yield 'multiple conflicts' => ['Forced SDH Commentary', false, false, false, 1];
    }

    #[DataProvider('titleConflicts')]
    public function testTitleConflictsRespectKnownFlags(string $title, ?bool $forced, ?bool $commentary, ?bool $sdh, int $count): void
    {
        self::assertCount($count, $this->find(TrackIssueCode::TitleFlagConflict, $this->evaluate([
            $this->track(2, title: $title, forced: $forced, flags: ['commentary' => $commentary, 'hearing_impaired' => $sdh]),
        ])));
    }

    public function testCompetingDefaultsPreserveLegitimateAlternatives(): void
    {
        $audio = [
            $this->track(1, StreamKind::Audio, default: true, channels: 2),
            $this->track(2, StreamKind::Audio, default: true, channels: 6, layout: 'L R C LFE Ls Rs'),
            $this->track(3, StreamKind::Audio, language: 'ja', default: true, channels: 6),
            $this->track(4, StreamKind::Audio, default: true, channels: 6, title: 'Commentary'),
            $this->track(5, StreamKind::Audio, default: true, channels: null),
        ];
        self::assertCount(0, $this->find(TrackIssueCode::CompetingDefaults, $this->evaluate($audio)));
        $audio[] = $this->track(6, StreamKind::Audio, default: true, channels: 6, layout: 'l r c lfe ls rs', format: 'E-AC-3');
        $group = $this->find(TrackIssueCode::CompetingDefaults, $this->evaluate($audio));
        self::assertCount(1, $group);
        self::assertSame([2, 6], array_map(static fn(TrackIssueRef $ref): int => $ref->order, $group[0]->tracks));
    }

    public function testDefaultSubtitleRolesAndUnknownLanguages(): void
    {
        self::assertCount(0, $this->find(TrackIssueCode::CompetingDefaults, $this->evaluate([
            $this->track(2, default: true), $this->track(3, default: true, title: 'SDH'),
            $this->track(4, default: true, language: 'und'), $this->track(5, default: true, language: 'und'),
        ])));
        $group = $this->find(TrackIssueCode::CompetingDefaults, $this->evaluate([
            $this->track(2, default: true), $this->track(3, default: true), $this->track(4, default: true),
        ]));
        self::assertCount(1, $group);
        self::assertCount(3, $group[0]->tracks);
    }

    public function testMissingLanguageAndDisabledSelections(): void
    {
        $issues = $this->evaluate([
            $this->track(0, StreamKind::Video, language: ''), $this->track(1, StreamKind::Audio, language: 'und'),
            $this->track(2, language: ''), $this->track(3, language: 'mul'), $this->track(4, language: 'zxx'),
            $this->track(5, forced: true, default: true, flags: ['enabled' => false]),
        ]);
        self::assertCount(2, $this->find(TrackIssueCode::UnknownTrackLanguage, $issues)[0]->tracks);
        $disabled = $this->find(TrackIssueCode::DisabledSelectionTrack, $issues);
        self::assertCount(1, $disabled);
        self::assertSame(['default' => true, 'forced' => true], $disabled[0]->evidence->facts);
    }

    public function testOnlySpecialAudioAndHardSafety(): void
    {
        $regular = $this->track(1, StreamKind::Audio);
        $commentary = $this->track(2, StreamKind::Audio, title: 'Commentary');
        $described = $this->track(3, StreamKind::Audio, title: 'Audio Description');
        $source = $this->source([$regular, $commentary, $described]);
        $issues = $this->evaluate([$commentary, $described], $source);
        self::assertCount(1, $this->find(TrackIssueCode::OnlySpecialAudio, $issues));
        $none = $this->evaluate([], $source);
        self::assertSame([], $this->find(TrackIssueCode::OnlySpecialAudio, $none));
        self::assertSame('hard', $this->find(TrackIssueCode::NoTracks, $none)[0]->code->blocking()->value);
        $source = $this->source([$this->track(0, StreamKind::Video), $regular]);
        self::assertCount(1, $this->find(TrackIssueCode::LastAudioRemoved, $this->evaluate([$source->tracks[0]], $source)));
    }

    public function testSubtitleLossRequiresActualRemoval(): void
    {
        $full = $this->track(2);
        $forced = $this->track(3, forced: true);
        $source = $this->source([$full, $forced]);
        self::assertCount(1, $this->find(TrackIssueCode::LastFullSubtitleRemoved, $this->evaluate([$forced], $source)));
        self::assertCount(1, $this->find(TrackIssueCode::LastForcedSubtitleRemoved, $this->evaluate([$full], $source)));
        self::assertCount(0, $this->find(TrackIssueCode::LastForcedSubtitleRemoved, $this->evaluate([$full, $this->track(3)], $source)));
        self::assertCount(0, $this->find(TrackIssueCode::LastFullSubtitleRemoved, $this->evaluate([$forced])));
        self::assertCount(0, $this->find(
            TrackIssueCode::LastForcedSubtitleRemoved,
            $this->evaluate([$full], $source, [TrackIssueRef::fromSnapshot($forced)->identity()]),
        ));
    }

    public function testForcedCompetitionRequiresPlayerFlagsAndKnownLanguage(): void
    {
        $issues = $this->evaluate([
            $this->track(2, forced: true), $this->track(3, forced: true, format: 'PGS'),
            $this->track(4, forced: true, language: 'ja'), $this->track(5, title: 'Signs'),
            $this->track(6, forced: true, flags: ['enabled' => false]),
        ]);
        $groups = $this->find(TrackIssueCode::CompetingForcedSubtitles, $issues);
        self::assertCount(1, $groups);
        self::assertCount(2, $groups[0]->tracks);
    }

    /**
     * A MOV holds only the languages of QuickTime's own table and no Commentary flag, so the dialog
     * says an edit to Zulu or a commentary track cannot be held, which an MP4 holds.
     */
    public function testAMovSaysWhatItCannotHold(): void
    {
        $english = $this->track(2, default: true);
        $zulu = $this->track(2, language: 'zu', default: true);
        $commentary = $this->track(2, default: true, flags: ['commentary' => true]);
        $german = $this->track(2, language: 'de', default: true);

        $issues = $this->find(TrackIssueCode::MovCannotHold, $this->evaluate([$zulu], $this->source([$english], 'mov')));
        self::assertCount(1, $issues);
        self::assertSame(NameMark::fromStars('A MOV file cannot hold this edit, because it cannot hold the language Zulu. Turn on *Convert Unsupported Videos to MKV* to edit it.'), $issues[0]->message);
        self::assertCount(1, $this->find(TrackIssueCode::MovCannotHold, $this->evaluate([$commentary], $this->source([$english], 'mov'))));
        self::assertCount(0, $this->find(TrackIssueCode::MovCannotHold, $this->evaluate([$german], $this->source([$english], 'mov'))));
        self::assertCount(0, $this->find(TrackIssueCode::MovCannotHold, $this->evaluate([$zulu], $this->source([$english], 'mp4'))));
        self::assertCount(0, $this->find(TrackIssueCode::MovCannotHold, $this->evaluate([$zulu], $this->source([$zulu], 'mov'))), 'A language the dialog leaves is the file\'s own.');
    }

    /**
     * No video of the MP4 family keeps the Original flag, so the dialog's check says so for an MP4,
     * an M4V, and a MOV alike, in the file's own container, and an MKV holds it.
     */
    public function testNoVideoOfTheMp4FamilyHoldsTheOriginalFlag(): void
    {
        $english = $this->track(2, default: true);
        $original = $this->track(2, default: true, flags: ['original' => true]);
        $messages = [];
        foreach (['mp4', 'm4v', 'mov', 'mkv'] as $container) {
            $messages[$container] = array_map(static fn($issue): string => $issue->message, $this->find(TrackIssueCode::MovCannotHold, $this->evaluate([$original], $this->source([$english], $container))));
        }

        self::assertSame([
            'mp4' => [NameMark::fromStars('An MP4 file cannot hold this edit, because it cannot hold the *Original* flag. Turn on *Convert Unsupported Videos to MKV* to edit it.')],
            'm4v' => [NameMark::fromStars('An M4V file cannot hold this edit, because it cannot hold the *Original* flag. Turn on *Convert Unsupported Videos to MKV* to edit it.')],
            'mov' => [NameMark::fromStars('A MOV file cannot hold this edit, because it cannot hold the *Original* flag. Turn on *Convert Unsupported Videos to MKV* to edit it.')],
            'mkv' => [],
        ], $messages);
    }

    public function testMp4RefusalUsesActualDefaultProjection(): void
    {
        $track = $this->track(2, default: false);
        $source = $this->source([$track], 'mp4');
        self::assertCount(1, $this->find(TrackIssueCode::Mp4DefaultsCleared, $this->evaluate([$track], $source)));
        self::assertCount(0, $this->find(TrackIssueCode::Mp4DefaultsCleared, $this->evaluate([$this->track(2, default: true)], $source)));
        self::assertCount(0, $this->find(TrackIssueCode::Mp4DefaultsCleared, $this->evaluate([$this->track(2, default: null)], $source)));
    }

    public function testMessagesNameTracksByTheirRowLabelAndLanguagesByName(): void
    {
        $issues = $this->evaluate([
            $this->track(0, StreamKind::Video),
            $this->track(1, StreamKind::Audio, default: true, channels: 6),
            $this->track(2, StreamKind::Audio, default: true, channels: 6),
            $this->track(3, count: 1372, forced: true),
            $this->track(4, count: 1411),
            $this->track(5, title: 'English (forced)'),
            $this->track(6, language: ''),
        ]);
        $ratio = $this->find(TrackIssueCode::ForcedCueRatio, $issues)[0];
        self::assertSame("S1 is forced but has 1,372 cues, 97% of S2's 1,411. It may contain full dialogue.", $ratio->message);
        self::assertSame(['text:uid:3' => 'S1'], $ratio->labels);
        self::assertSame('A1 and A2 are both default English 5.1 audio tracks. Players pick one, so choose which.', $this->find(TrackIssueCode::CompetingDefaults, $issues)[0]->message);
        self::assertSame('S3 is titled "English (forced)", but its Forced flag is off.', $this->find(TrackIssueCode::TitleFlagConflict, $issues)[0]->message);
        self::assertSame('S4 has no language. Players may not select it as intended.', $this->find(TrackIssueCode::UnknownTrackLanguage, $issues)[0]->message);
    }

    public function testLabelsCountOnlyKeptTracksSoARemovalRenumbersTheRest(): void
    {
        $removed = $this->track(2, title: 'Signs', forced: true);
        $kept = $this->track(3, count: 65);
        $reference = $this->track(4, count: 1200);
        $issues = $this->evaluate([$kept, $reference], $this->source([$removed, $kept, $reference]));
        self::assertSame("S1 has only 65 cues, 5% of S2's 1,200. It may be incomplete or hold only signs and foreign dialogue.", $this->find(TrackIssueCode::SparseFullSubtitle, $issues)[0]->message);
        self::assertSame('Only full English subtitles remain. The forced English subtitles are removed or disabled.', $this->find(TrackIssueCode::LastForcedSubtitleRemoved, $issues)[0]->message);
    }

    public function testProjectionRejectsStaleIdentityAndPreservesUnknownsAndSubtags(): void
    {
        $source = $this->source([$this->track(2, language: 'en-GB', forced: null)]);
        $spec = TrackSpecFactory::create(2, '2', StreamKind::Text, null, new TrackTitleEdit('set', 'Forced'), ['default' => TrackFlagEdit::On]);
        $result = TrackOutputProjectionFactory::entry($source, new TrackEditEntry(1, '/a.mkv', 'mkv', [$spec], $source->sourceRefs()));
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $effective = $result->getValue()->tracks[0];
        self::assertSame('en-GB', $effective->rawLanguage);
        self::assertSame(TrackFlagState::Unknown, $effective->flag('forced'));
        self::assertSame(TrackFlagState::KnownTrue, $effective->flag('default'));
        self::assertSame('Forced', $effective->title);
        $wrong = TrackSpecFactory::create(2, 'stale', StreamKind::Text, null, new TrackTitleEdit(), []);
        self::assertTrue(TrackOutputProjectionFactory::entry($source, new TrackEditEntry(1, '/a.mkv', 'mkv', [$wrong], $source->sourceRefs()))->isFailure());
    }

    /** @param array<string,?bool> $flags */
    private function track(int $order, StreamKind $kind = StreamKind::Text, string $language = 'en', string $title = '', string $format = 'UTF-8', ?int $count = null, ?bool $forced = false, ?bool $default = false, ?int $channels = null, string $layout = '', array $flags = []): TrackSnapshot
    {
        $states = ['forced' => $forced, 'default' => $default, 'enabled' => true, 'commentary' => null, 'hearing_impaired' => null, 'visual_impaired' => null];
        foreach ($flags as $key => $value) {
            $states[$key] = $value;
        }
        return TrackSnapshotFactory::create(
            (string) $order,
            $kind,
            $order,
            $order,
            $language,
            $language,
            $title,
            $format,
            $channels,
            $layout,
            '',
            array_map(TrackFlagState::fromNullable(...), $states),
            cueCount: $count,
        );
    }

    /** @param list<TrackSnapshot> $tracks */
    private function source(array $tracks, string $container = 'mkv'): TrackFileSnapshot
    {
        return new TrackFileSnapshot(1, '/a.mkv', $container, 'en', $tracks);
    }

    /**
     * @param list<TrackSnapshot> $tracks
     * @param list<string> $placeholders
     * @return list<TrackIssue>
     */
    private function evaluate(array $tracks, ?TrackFileSnapshot $source = null, array $placeholders = []): array
    {
        $languages = new TrackLanguageNormalizer(new LanguageUtils());
        $roles = new TrackRoleDetector();
        return (new TrackMetadataIssueEvaluator(new TrackSelectionGroups($languages, $roles), $roles, $languages, new LanguageUtils()))
            ->evaluate(new TrackOutputProjection($source ?? $this->source($tracks), $tracks), $placeholders);
    }

    /**
     * @param list<TrackIssue> $issues
     * @return list<TrackIssue>
     */
    private function find(TrackIssueCode $code, array $issues): array
    {
        return array_values(array_filter($issues, static fn(TrackIssue $issue): bool => $issue->code === $code));
    }
}
