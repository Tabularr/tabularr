<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\TrackEditor;

use App\Tasks\TrackEdit\Issues\TrackIssue;
use App\Tasks\TrackEdit\Issues\TrackIssueCode;
use App\Tasks\TrackEdit\Issues\TrackIssueEvidence;
use App\Tasks\TrackEdit\Issues\TrackIssueRef;
use App\Tasks\TrackEdit\Issues\TrackIssueSource;
use App\Tasks\TrackEdit\StreamKind;
use App\Web\Services\TrackEditor\TrackIssuePresenter;
use PHPUnit\Framework\TestCase;

/** Pins the complete browser reconciliation payload with nonempty evidence and actions. */
final class TrackIssuePresenterTest extends TestCase
{
    public function testThePayloadCarriesEveryIssueFieldAndNormalizesDuplicates(): void
    {
        $ref = new TrackIssueRef('uid-4', StreamKind::Audio, 4);
        $issue = new TrackIssue(
            TrackIssueCode::LastAudioRemoved,
            42,
            [$ref],
            'Keep an audio track.',
            new TrackIssueEvidence(['remaining' => 0], [$ref]),
            [new TrackIssueSource('editor', 'preview')],
            actions: ['restore'],
            labels: ['audio:uid:uid-4' => 'A2'],
        );
        $reference = ['uid' => 'uid-4', 'stream_kind' => 'audio', 'source_stream_order' => 4];

        self::assertSame([[
            'code' => 'last_audio_removed',
            'identity' => 'last_audio_removed:42:audio:uid:uid-4:',
            'severity' => 'error',
            'blocking' => 'hard',
            'scope' => 'tracks',
            'media_file_id' => 42,
            'track_refs' => [$reference],
            'track_labels' => ['audio:uid:uid-4' => 'A2'],
            'title' => 'No audio track',
            'message' => 'Keep an audio track.',
            'evidence' => ['facts' => ['remaining' => 0], 'references' => [$reference]],
            'sources' => [['producer' => 'editor', 'context' => 'preview']],
            'confidence' => 'factual',
            'actions' => ['restore'],
            'evidence_fingerprint' => hash('sha256', '{"facts":{"remaining":0},"references":[{"uid":"uid-4","stream_kind":"audio","source_stream_order":4}]}'),
            'priority' => 2,
        ]], TrackIssuePresenter::payload([$issue, $issue]));
    }
}
