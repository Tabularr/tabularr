<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Extraction\EmbeddedText;

use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextKey;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextManifest;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextTrack;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextTrackKind;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/** Covers {@see EmbeddedTextManifest}: finding a track and refusing a manifest for another entry. */
final class EmbeddedTextManifestTest extends TestCase
{
    use AssertsResults;
    use \Tests\Support\DataRoot\PinsADataRootForDiagnostics;

    private function manifest(): EmbeddedTextManifest
    {
        return EmbeddedTextManifest::fromExtraction(new EmbeddedTextKey(3, 100, 200), [
            new EmbeddedTextTrack(2, '111', 'S_TEXT/UTF8', EmbeddedTextTrackKind::Text, 't2.srt', 'srt'),
            new EmbeddedTextTrack(4, '222', 'S_TEXT/ASS', EmbeddedTextTrackKind::Text, 't4.ass', 'ass'),
            new EmbeddedTextTrack(6, null, 'S_VOBSUB', EmbeddedTextTrackKind::Unsupported),
        ], 1790000000);
    }

    public function testATrackIsFoundByItsUid(): void
    {
        self::assertSame(4, $this->manifest()->findTrack('222', null)?->streamOrder);
    }

    public function testAUidThatMatchesNothingDoesNotFallBackToTheStreamOrder(): void
    {
        self::assertNull($this->manifest()->findTrack('999', 2));
    }

    /**
     * MediaInfo gives a track of a WebM a UID and ffprobe, which lists the tracks of every container
     * but MKV, gives none, so the two are the same track by their place in the file.
     */
    public function testAUidFindsATrackTheExtractionListedWithoutOne(): void
    {
        $webm = EmbeddedTextManifest::fromExtraction(new EmbeddedTextKey(3, 100, 200), [
            new EmbeddedTextTrack(3, null, 'webvtt', EmbeddedTextTrackKind::Text, 't3.vtt', 'vtt'),
        ], 1790000000);

        self::assertSame('t3.vtt', $webm->findTrack('7402181', 3)?->fileName);
        self::assertNull($webm->findTrack('7402181', 2));
        self::assertNull($webm->findTrack('7402181', null));
    }

    public function testATrackWithoutAUidIsFoundByItsStreamOrder(): void
    {
        self::assertSame(EmbeddedTextTrackKind::Unsupported, $this->manifest()->findTrack(null, 6)?->kind);
        self::assertSame(2, $this->manifest()->findTrack('', 2)?->streamOrder);
        self::assertNull($this->manifest()->findTrack(null, 9));
        self::assertNull($this->manifest()->findTrack(null, null));
    }

    public function testJsonRoundTrips(): void
    {
        $manifest = $this->manifest();

        $again = EmbeddedTextManifest::fromJson(self::assertSucceeded($manifest->toJson()), $manifest->key, $jsonProblem);

        self::assertEquals($manifest, $again);
    }

    public function testAManifestWrittenForAnotherEntryIsRefused(): void
    {
        $json = self::assertSucceeded($this->manifest()->toJson());

        self::assertNull(EmbeddedTextManifest::fromJson($json, new EmbeddedTextKey(3, 100, 201), $jsonProblem));
    }

    public function testAManifestWithOneBadTrackIsRefusedWhole(): void
    {
        $json = str_replace('"t4.ass"', '"..\/escape.srt"', self::assertSucceeded($this->manifest()->toJson()), $count);
        self::assertSame(1, $count);

        self::assertNull(EmbeddedTextManifest::fromJson($json, new EmbeddedTextKey(3, 100, 200), $jsonProblem));
    }

    public function testAManifestWithoutAnyTrackListIsRefused(): void
    {
        $data = json_decode(self::assertSucceeded($this->manifest()->toJson()), true);
        self::assertIsArray($data);
        unset($data['tracks']);

        self::assertNull(EmbeddedTextManifest::fromJson((string) json_encode($data), new EmbeddedTextKey(3, 100, 200), $jsonProblem));
    }

    public function testTextThatIsNotAManifestIsRefused(): void
    {
        $key = new EmbeddedTextKey(3, 100, 200);

        self::assertNull(EmbeddedTextManifest::fromJson('', $key, $jsonProblem));
        self::assertNull(EmbeddedTextManifest::fromJson('{"version":1', $key, $jsonProblem));
        self::assertNull(EmbeddedTextManifest::fromJson('{"version":' . (EmbeddedTextManifest::VERSION + 1) . ',"entry":"3-100-200","extracted_at":1,"tracks":[]}', $key, $jsonProblem));
    }

    /**
     * 694: version 2 kept the times mkvextract gives an MKV, which for an MKV whose clock starts
     * far from 0 are not the player's, so such an extraction is made again when asked for.
     */
    public function testAManifestOfTheVersionThatKeptAnMkvsOwnTimesIsRefused(): void
    {
        self::assertNull(EmbeddedTextManifest::fromJson('{"version":2,"entry":"3-100-200","extracted_at":1,"tracks":[]}', new EmbeddedTextKey(3, 100, 200), $jsonProblem));
    }

    public function testAManifestOfTheVersionThatKeptNoPgsStreamIsRefused(): void
    {
        self::assertNull(EmbeddedTextManifest::fromJson('{"version":1,"entry":"3-100-200","extracted_at":1,"tracks":[]}', new EmbeddedTextKey(3, 100, 200), $jsonProblem));
    }
}
