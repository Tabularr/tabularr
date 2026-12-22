<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Controllers;

use App\MediaProcessing\Subtitles\Analysis\Embedded\EmbeddedSubtitleAnalysis;
use App\MediaProcessing\Subtitles\Analysis\Embedded\EmbeddedSubtitleAnalysisRepository;
use App\MediaProcessing\Subtitles\Analysis\Embedded\EmbeddedSubtitleAnalysisService;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageDetection;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageEvidence;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextExtractionLauncher;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextKey;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextManifest;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextStore;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextTrack;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextTrackKind;
use App\Web\Controllers\TrackEditorController;
use App\Web\Http\Request;
use App\Web\Services\TrackEditor\TrackIssueRefreshService;
use Tests\Support\AssertsResults;
use Tests\Support\Web\ControllerDatabaseTest;

/** Exercises cached diagnosis and source validation over the migrated SQLite runtime. */
final class TrackIssueAnalysisDatabaseTest extends ControllerDatabaseTest
{
    use AssertsResults;
    protected function setUp(): void
    {
        parent::setUp();
        $launcher = $this->createMock(EmbeddedTextExtractionLauncher::class);
        $launcher->expects(self::never())->method('launch');
        $this->replaceService(EmbeddedTextExtractionLauncher::class, $launcher);
    }

    public function testParsedAnalysisSurvivesExtractionEvictionAndRejectsChangedSourceBytes(): void
    {
        $key = $this->key();
        $store = $this->service(EmbeddedTextStore::class);
        $track = new EmbeddedTextTrack(2, null, 'S_TEXT/UTF8', EmbeddedTextTrackKind::Text, 'track.srt', 'srt');
        $manifest = EmbeddedTextManifest::fromExtraction($key, [$track], time());
        self::assertTrue($store->writeManifest($manifest)->isSuccess());
        file_put_contents($store->trackPath($key, $track), "1\n00:00:01,000 --> 00:00:04,000\nHello world.\n");
        $analysisResults = $this->service(EmbeddedSubtitleAnalysisService::class)->ready(1, $this->video());
        self::assertSame([4000], $analysisResults['text:order:2']->ends);
        self::assertTrue($store->delete($key));
        self::assertEquals($analysisResults, $this->service(EmbeddedSubtitleAnalysisService::class)->ready(1, $this->video()));
        file_put_contents($this->video(), 'Changed source bytes');
        clearstatcache();
        self::assertSame([], $this->service(EmbeddedSubtitleAnalysisService::class)->ready(1, $this->video()));
        $repository = $this->service(EmbeddedSubtitleAnalysisRepository::class);
        self::assertTrue($repository->save($this->key(), $analysisResults['text:order:2'])->isSuccess());
        self::assertSame([], $repository->find($key)->getValue());
        self::assertCount(1, $repository->find($this->key())->getValue());
    }

    public function testPersistedLanguageVerdictFollowsThePendingTagAndDisabledEdit(): void
    {
        $analysis = new EmbeddedSubtitleAnalysis(
            'text:order:2',
            'srt',
            'signature',
            [1000],
            [],
            true,
            true,
            false,
            new LanguageDetection('ES', 0.99, 'EN', 0.05, LanguageEvidence::Sufficient),
        );
        self::assertTrue($this->service(EmbeddedSubtitleAnalysisRepository::class)->save($this->key(), $analysis)->isSuccess());
        $checks = $this->service(TrackIssueRefreshService::class);
        $report = $checks->evaluate($this->plan('en'))->getValue();
        self::assertContains('subtitle_language_mismatch', array_map(static fn($issue): string => $issue->code->value, $report->issues));
        self::assertSame('Ready', $report->analysis[1][0]['state']);
        self::assertNotContains('subtitle_language_mismatch', array_map(static fn($issue): string => $issue->code->value, $checks->evaluate($this->plan('es'))->getValue()->issues));
        self::assertNotContains('subtitle_language_mismatch', array_map(static fn($issue): string => $issue->code->value, $checks->evaluate($this->plan('en', false))->getValue()->issues));
    }

    public function testAnalysisAvailabilityIsNeutralAndBitmapTimingHasNoInventedTextVerdict(): void
    {
        $checks = $this->service(TrackIssueRefreshService::class);
        self::assertSame('Not analyzed', $checks->evaluate($this->plan())->getValue()->analysis[1][0]['state']);
        self::assertSucceeded($this->service(EmbeddedTextStore::class)->recordFailure($this->key(), 'Fixture extraction failed'));
        $report = $checks->evaluate($this->plan())->getValue();
        self::assertSame('Failed', $report->analysis[1][0]['state']);
        self::assertSame([], $report->issues);
        $bitmap = new EmbeddedSubtitleAnalysis('text:order:2', 'pgs', '', [1000], [], false, false, false, null);
        self::assertTrue($this->service(EmbeddedSubtitleAnalysisRepository::class)->save($this->key(), $bitmap)->isSuccess());
        $report = $checks->evaluate($this->plan())->getValue();
        self::assertSame('Ready', $report->analysis[1][0]['state']);
        self::assertStringContainsString('Its cues are pictures', $report->analysis[1][0]['detail']);
        self::assertSame([], $report->issues);
    }

    public function testRefreshEchoesRevisionAndIgnoresBrowserAnalysisEvidence(): void
    {
        $plan = $this->plan();
        $response = $this->service(TrackEditorController::class)->editTracksIssues(new Request('POST', '/', body: [
            'issue_request' => json_encode(['revision' => 12, 'plan' => $plan, 'evidence' => ['ratio' => 1]], JSON_THROW_ON_ERROR),
        ]));
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('"revision":12', $response->getBody());
        self::assertStringNotContainsString('forced_cue_ratio', $response->getBody());
    }

    /**
     * A language Tabularr does not know, typed into a track of the dialog, is a problem of that
     * track, so the dialog's checks keep running and name it, rather than the whole check answering
     * 400 and the dialog saying its checks are unavailable. Apply cannot start such an edit, because
     * the launch refuses it, so the problem is an error.
     */
    public function testALanguageTabularrDoesNotKnowIsAProblemOfItsOwn(): void
    {
        $response = $this->service(TrackEditorController::class)->editTracksIssues(new Request('POST', '/', body: [
            'issue_request' => json_encode(['revision' => 3, 'plan' => $this->plan('frzu')], JSON_THROW_ON_ERROR),
        ]));
        $report = $this->service(TrackIssueRefreshService::class)->evaluate($this->plan('frzu'))->getValue();
        $unknown = array_values(array_filter($report->issues, static fn($issue): bool => $issue->code->value === 'language_not_known'));

        self::assertSame([200, 1, 'Tabularr does not know the language "frzu". Enter a language code, such as en or eng, or choose one with the Pick language button.', 'error'], [
            $response->getStatusCode(), count($unknown), $unknown[0]->message ?? null, ($unknown[0] ?? null)?->code->severity()->value,
        ]);
    }

    public function testAnalyzeValidatesEverySourceBeforeStartingAnyExtraction(): void
    {
        $plan = $this->plan();
        $plan['entries'][] = ['media_file_id' => 3, 'path' => '/untrusted/path.mkv', 'container' => 'mkv', 'tracks' => []];
        $result = $this->service(TrackIssueRefreshService::class)->evaluate($plan, true);
        self::assertTrue($result->isSuccess());
        self::assertSame('stale_identity', $result->getValue()->issues[0]->code->value);
        self::assertSame([], $result->getValue()->analysis);
    }

    private function video(): string
    {
        return $this->libraryPath . '/Example/episode.mkv';
    }

    private function key(): EmbeddedTextKey
    {
        $key = EmbeddedTextKey::forFile(1, $this->video());
        self::assertNotNull($key);
        return $key;
    }

    /** @return array{version:int,entries:list<array<string,mixed>>} */
    private function plan(string $language = 'en', bool $enabled = true): array
    {
        return ['version' => 2, 'entries' => [['media_file_id' => 1, 'path' => $this->video(), 'container' => 'mkv', 'tracks' => [
            ['source_stream_order' => 0, 'uid' => 'video-uid', 'stream_kind' => 'video', 'title_edit' => ['operation' => 'leave'], 'flags' => []],
            ['source_stream_order' => 1, 'uid' => 'audio-uid', 'stream_kind' => 'audio', 'title_edit' => ['operation' => 'leave'], 'flags' => []],
            ['source_stream_order' => 2, 'uid' => null, 'stream_kind' => 'text', 'language_edit' => $language, 'title_edit' => ['operation' => 'leave'], 'flags' => ['enabled' => $enabled ? 'on' : 'off']],
        ]]]];
    }
}
