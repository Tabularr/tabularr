<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit\Issues;

use App\Tasks\TrackEdit\Compiler\TrackCompilationNoteCode;
use App\Tasks\TrackEdit\Compiler\TrackCompilationWarning;
use App\Tasks\TrackEdit\Issues\TrackIssue;
use App\Tasks\TrackEdit\Issues\TrackIssueBlocking;
use App\Tasks\TrackEdit\Issues\TrackIssueCode;
use App\Tasks\TrackEdit\Issues\TrackIssueCollection;
use App\Tasks\TrackEdit\Issues\TrackIssueEvidence;
use App\Tasks\TrackEdit\Issues\TrackIssueRef;
use App\Tasks\TrackEdit\Issues\TrackIssueSource;
use App\Tasks\TrackEdit\Issues\TrackPresetIssueMapper;
use App\Tasks\TrackEdit\StreamKind;
use PHPUnit\Framework\TestCase;

final class TrackIssueCollectionTest extends TestCase
{
    public function testDuplicateFindingsMergeAllSourcesActionsAndLabels(): void
    {
        $ref = new TrackIssueRef('7', StreamKind::Text, 3);
        $firstSources = [new TrackIssueSource('preset', 'First'), new TrackIssueSource('preset', 'Second')];
        $secondSources = [new TrackIssueSource('check', 'First'), new TrackIssueSource('check', 'Second')];
        $issues = TrackIssueCollection::normalize([
            new TrackIssue(TrackIssueCode::CompetingDefaults, 1, [$ref], 'First', sources: $firstSources, actions: ['inspect', 'edit'], labels: ['a' => 'A']),
            new TrackIssue(TrackIssueCode::CompetingDefaults, 1, [$ref], 'Second', sources: $secondSources, actions: ['edit', 'review'], labels: ['b' => 'B']),
        ]);
        self::assertCount(1, $issues);
        self::assertSame([...$firstSources, ...$secondSources], $issues[0]->sources);
        self::assertSame(['inspect', 'edit', 'review'], $issues[0]->actions);
        self::assertSame(['a' => 'A', 'b' => 'B'], $issues[0]->labels);
    }

    public function testSupersessionTransfersEvidenceAndSourcesForEachTrack(): void
    {
        $findings = [];
        foreach ([3, 4] as $order) {
            $ref = new TrackIssueRef('u' . $order, StreamKind::Text, $order);
            $reference = new TrackIssueRef('r' . $order, StreamKind::Text, $order + 10);
            $findings[] = new TrackIssue(TrackIssueCode::ForcedCueRatio, 1, [$ref], 'Ratio', new TrackIssueEvidence(['ratio' => 0.7], [$reference]), [new TrackIssueSource('metadata')]);
            $findings[] = new TrackIssue(TrackIssueCode::ForcedFullDialogue, 1, [$ref], 'Dialogue', new TrackIssueEvidence(['dialogue' => true], [$ref]), [new TrackIssueSource('subtitle')]);
        }
        $issues = TrackIssueCollection::normalize($findings);
        self::assertCount(2, $issues);
        foreach ($issues as $issue) {
            self::assertSame(TrackIssueCode::ForcedFullDialogue, $issue->code);
            self::assertSame(['dialogue' => true, 'ratio' => 0.7], $issue->evidence->facts);
            self::assertCount(2, $issue->evidence->references);
            self::assertSame(['subtitle', 'metadata'], array_map(static fn(TrackIssueSource $source): string => $source->producer, $issue->sources));
        }
    }

    public function testIdentityAndFingerprintIgnoreInputOrdering(): void
    {
        $firstRef = new TrackIssueRef('a', StreamKind::Audio, 1);
        $secondRef = new TrackIssueRef('b', StreamKind::Audio, 2);
        $first = new TrackIssue(TrackIssueCode::CompetingDefaults, 1, [$firstRef, $secondRef], 'First', new TrackIssueEvidence(['z' => 1, 'a' => 2], [$firstRef]));
        $second = new TrackIssue(TrackIssueCode::CompetingDefaults, 1, [$secondRef, $firstRef], 'Second', new TrackIssueEvidence(['a' => 2, 'z' => 1], [$firstRef]));
        self::assertSame($first->identity, $second->identity);
        self::assertSame('competing_defaults:1:audio:uid:a,audio:uid:b:', $first->identity);
        self::assertSame($first->evidenceFingerprint, $second->evidenceFingerprint);
        self::assertSame(['uid' => 'a', 'stream_kind' => 'audio', 'source_stream_order' => 1], $firstRef->toArray());
        self::assertSame('text:order:3', (new TrackIssueRef(null, StreamKind::Text, 3))->identity());
        self::assertSame('text:order:4', (new TrackIssueRef('', StreamKind::Text, 4))->identity());
        self::assertSame('checks_unavailable:selection::retry', (new TrackIssue(TrackIssueCode::ChecksUnavailable, null, [], '', discriminator: 'retry'))->identity);
        self::assertSame(['facts' => ['a' => 2, 'z' => 1], 'references' => [$firstRef->toArray()]], $first->evidence->toArray());
        self::assertSame(['producer' => 'preset', 'context' => 'Audio'], (new TrackIssueSource('preset', 'Audio'))->toArray());
    }

    public function testScopesAndHardBlocksHaveIndependentContracts(): void
    {
        $ref = new TrackIssueRef('a', StreamKind::Audio, 1);
        self::assertSame('selection', (new TrackIssue(TrackIssueCode::ChecksUnavailable, null, [], ''))->scope()->value);
        self::assertSame('file', (new TrackIssue(TrackIssueCode::NoTracks, 1, [], ''))->scope()->value);
        self::assertSame('tracks', (new TrackIssue(TrackIssueCode::TitleFlagConflict, 1, [$ref], ''))->scope()->value);
        foreach ([TrackIssueCode::NoTracks, TrackIssueCode::LastVideoRemoved, TrackIssueCode::LastAudioRemoved, TrackIssueCode::InvalidPlan, TrackIssueCode::StaleIdentity] as $code) {
            self::assertSame(TrackIssueBlocking::Hard, $code->blocking());
        }
        self::assertSame(TrackIssueBlocking::None, TrackIssueCode::Mp4DefaultsCleared->blocking(), 'an MKV can hold the edit, so Apply asks rather than refuses');
    }

    public function testIdentityDeduplicatesOriginsWithoutDeduplicatingFiles(): void
    {
        $ref = new TrackIssueRef('7', StreamKind::Text, 3);
        $issues = TrackIssueCollection::normalize([
            new TrackIssue(TrackIssueCode::CompetingDefaults, 1, [$ref], 'Translated message', sources: [new TrackIssueSource('preset', 'Audio')]),
            new TrackIssue(TrackIssueCode::CompetingDefaults, 1, [$ref], 'Different presentation', sources: [new TrackIssueSource('track_check')]),
            new TrackIssue(TrackIssueCode::CompetingDefaults, 2, [$ref], 'Translated message'),
        ]);
        self::assertCount(2, $issues);
        self::assertCount(2, $issues[0]->sources);
        self::assertNotSame($issues[0]->identity, $issues[1]->identity);
    }

    public function testEvidenceChangePreservesIdentityButInvalidatesDismissal(): void
    {
        $ref = new TrackIssueRef('7', StreamKind::Text, 3);
        $first = new TrackIssue(TrackIssueCode::ForcedCueRatio, 1, [$ref], '', new TrackIssueEvidence(['ratio' => 0.6]));
        $changed = new TrackIssue(TrackIssueCode::ForcedCueRatio, 1, [$ref], '', new TrackIssueEvidence(['ratio' => 0.7]));
        self::assertSame($first->identity, $changed->identity);
        self::assertNotSame($first->evidenceFingerprint, $changed->evidenceFingerprint);
    }

    public function testOnlyDeclaredSupersessionReducesCounts(): void
    {
        $ref = new TrackIssueRef('7', StreamKind::Text, 3);
        $issues = TrackIssueCollection::normalize([
            new TrackIssue(TrackIssueCode::ForcedCueRatio, 1, [$ref], ''),
            new TrackIssue(TrackIssueCode::ForcedFullDialogue, 1, [$ref], ''),
            new TrackIssue(TrackIssueCode::TitleFlagConflict, 1, [$ref], ''),
            new TrackIssue(TrackIssueCode::ForcedCueRatio, 2, [$ref], ''),
            new TrackIssue(TrackIssueCode::LastAudioRemoved, 1, [], ''),
        ]);
        self::assertCount(4, $issues);
        self::assertSame(TrackIssueCode::LastAudioRemoved, $issues[0]->code);
        self::assertCount(1, array_filter($issues, static fn(TrackIssue $issue): bool => $issue->code === TrackIssueCode::ForcedCueRatio));
    }

    public function testEveryProducerHasExplicitClassification(): void
    {
        self::assertCount(10, TrackCompilationNoteCode::cases());
        foreach (TrackCompilationNoteCode::cases() as $code) {
            self::assertSame(TrackIssueBlocking::None, TrackPresetIssueMapper::noteCode($code)->blocking());
        }
        self::assertCount(3, TrackCompilationWarning::cases());
        foreach (TrackCompilationWarning::cases() as $warning) {
            self::assertSame(TrackIssueBlocking::None, $warning->issueCode()->blocking());
            self::assertNotSame('', $warning->message());
        }
        foreach (TrackIssueCode::cases() as $code) {
            self::assertNotSame('', $code->title());
            self::assertSame($code->blocking() === TrackIssueBlocking::Hard ? 'error' : 'warning', $code->severity()->value);
        }
    }
}
