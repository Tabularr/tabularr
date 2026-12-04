<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Extraction;

use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\MediaProcessing\Extraction\ExtractedTrackPathPlanner;
use App\MediaProcessing\Extraction\ExtractionArguments;
use App\MediaProcessing\Extraction\ExtractionOutputVerifier;
use App\MediaProcessing\Extraction\ExtractionTrack;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Tests exact commands, stable names and rejection of incorrect extracted metadata. */
final class ExtractionCoreTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testFittedTracksKeepTheirLanguageNumberAndVideoSuffixes(): void
    {
        $planner = new ExtractedTrackPathPlanner(\Tests\Support\Config\FixedLongNameConfig::policy(), self::createStub(\App\Core\Utils\ResultHandler::class));
        $source = '/source/' . str_repeat('a', 250) . '.mkv';
        $audio = $planner->plan($source, '/output', [$this->track(), $this->track(2)], false, false);
        $video = $planner->plan($source, '/output', [], true, false);
        self::assertTrue($audio->isSuccess(), $audio->getMessage());
        self::assertTrue($video->isSuccess(), $video->getMessage());
        self::assertStringEndsWith('.track1.en.mka', $audio->getValue()[0]);
        self::assertStringEndsWith('.track2.en.mka', $audio->getValue()[1]);
        self::assertStringEndsWith('.video.mkv', $video->getValue()[0]);
        foreach ([...$audio->getValue(), ...$video->getValue()] as $path) {
            self::assertLessThanOrEqual(255, strlen(basename($path)));
            self::assertStringContainsString('...', $path);
        }
    }

    private function track(int $number = 1, string $language = 'en'): ExtractionTrack
    {
        return new ExtractionTrack($number, $number, 'audio', '42', 'A_AAC', $language, 120, 'Track ' . $number);
    }

    public function testAudioCommandSelectsOneTrackAndExcludesEveryOtherKind(): void
    {
        self::assertSame(['-o', '/output.mka', '--no-video', '--no-subtitles', '--no-buttons', '--no-attachments', '--no-chapters', '--no-global-tags', '--audio-tracks', '2', '/Movie 100%!.mp4'], ExtractionArguments::build('/Movie 100%!.mp4', '/output.mka', [2], false, true));
    }

    public function testVideoCommandSelectsAllVideoTracksAndMakesChaptersOptional(): void
    {
        $args = ['-o', '/output.mkv', '--no-audio', '--no-subtitles', '--no-buttons', '--no-attachments'];
        self::assertSame([...$args, '--no-global-tags', '--video-tracks', '0,3', '/source.mkv'], ExtractionArguments::build('/source.mkv', '/output.mkv', [0, 3], true, true));
        self::assertSame([...$args, '--no-chapters', '--no-global-tags', '--video-tracks', '0', '/source.mkv'], ExtractionArguments::build('/source.mkv', '/output.mkv', [0], true, false));
    }

    public function testPlannerNumbersDuplicatesAndUsesUndForMissingLanguage(): void
    {
        $result = (new ExtractedTrackPathPlanner(policy: \Tests\Support\Config\FixedLongNameConfig::policy(), resultHandler: self::createStub(\App\Core\Utils\ResultHandler::class)))->plan('/input/Movie.mkv', '/output', [$this->track(), $this->track(2), $this->track(3, '')], false, true);
        self::assertTrue($result->isSuccess());
        self::assertSame(['/output/.Movie.track1.en.mka', '/output/.Movie.track2.en.mka', '/output/.Movie.und.mka'], $result->getValue());
    }

    public function testPlannerKeepsTakenNamesStableForRepeatRuns(): void
    {
        $folder = $this->createTemporaryDirectory('extract-names');
        file_put_contents($folder . '/Movie.en.mka', 'existing');
        $result = (new ExtractedTrackPathPlanner(policy: \Tests\Support\Config\FixedLongNameConfig::policy(), resultHandler: self::createStub(\App\Core\Utils\ResultHandler::class)))->plan('/source/Movie.mp4', $folder, [$this->track()], false, false);
        self::assertTrue($result->isSuccess());
        self::assertSame([$folder . '/Movie.en.mka'], $result->getValue());
        self::assertSame('existing', file_get_contents($folder . '/Movie.en.mka'));
    }

    public function testVideoPathIsOneOutputAndUnsafeLanguageCannotEscape(): void
    {
        $planner = new ExtractedTrackPathPlanner(policy: \Tests\Support\Config\FixedLongNameConfig::policy(), resultHandler: self::createStub(\App\Core\Utils\ResultHandler::class));
        $video = $planner->plan('/source/Movie.mkv', '/output', [], true, false);
        self::assertTrue($video->isSuccess());
        self::assertSame(['/output/Movie.video.mkv'], $video->getValue());
        $audio = $planner->plan('/source/Movie.mkv', '/output', [$this->track(1, '../../escape')], false, true);
        self::assertTrue($audio->isSuccess());
        self::assertSame(['/output/.Movie.und.mka'], $audio->getValue());
    }

    /** @return array{tracks: list<array{type: string, properties: array{codec_id: string, language: string, uid: string, tag_duration?: string}}>, container: array{properties: array{duration: int}}, attachments: list<array{id: int}>, chapters: list<array{num_entries: int}>} */
    private function metadata(): array
    {
        return ['tracks' => [['type' => 'audio', 'properties' => ['codec_id' => 'A_AAC', 'language' => 'eng', 'uid' => '42', 'tag_duration' => '00:02:00.000000000']]], 'container' => ['properties' => ['duration' => 120_000_000_000]], 'attachments' => [], 'chapters' => []];
    }

    public function testVerifierAcceptsEquivalentLanguageAndOneSecondTolerance(): void
    {
        $verifier = new ExtractionOutputVerifier(new LanguageMatcher(new LanguageUtils()));
        self::assertTrue($verifier->verify($this->metadata(), [$this->track()], false)->isSuccess());
        $data = $this->metadata();
        $data['tracks'][0]['properties']['tag_duration'] = '00:01:59.000';
        self::assertTrue($verifier->verify($data, [$this->track()], false)->isSuccess());
        $data['tracks'][0]['properties']['tag_duration'] = '00:01:58.900';
        self::assertTrue($verifier->verify($data, [$this->track()], false)->isFailure());
    }

    public function testVerifierRejectsMissingExtraWrongKindUidCodecAndLanguageTracks(): void
    {
        $verifier = new ExtractionOutputVerifier(new LanguageMatcher(new LanguageUtils()));
        foreach (['missing', 'extra', 'kind', 'uid', 'codec', 'language', 'attachment', 'chapter', 'short-container'] as $case) {
            $data = $this->metadata();
            switch ($case) {
                case 'missing': $data['tracks'] = [];
                    break;
                case 'extra': $data['tracks'][] = $data['tracks'][0];
                    break;
                case 'kind': $data['tracks'][0]['type'] = 'video';
                    break;
                case 'uid': $data['tracks'][0]['properties']['uid'] = '43';
                    break;
                case 'codec': $data['tracks'][0]['properties']['codec_id'] = 'A_AC3';
                    break;
                case 'language': $data['tracks'][0]['properties']['language'] = 'jpn';
                    break;
                case 'attachment': $data['attachments'] = [['id' => 1]];
                    break;
                case 'chapter': $data['chapters'] = [['num_entries' => 1]];
                    break;
                case 'short-container': unset($data['tracks'][0]['properties']['tag_duration']);
                    $data['container']['properties']['duration'] = 100_000_000_000;
                    break;
            }
            self::assertTrue($verifier->verify($data, [$this->track()], false)->isFailure(), $case);
        }
    }

    /** A track that cannot carry its source's name is refused before anything is extracted. */
    public function testATrackNamePast255BytesIsRefusedNamingTheFile(): void
    {
        $planner = new ExtractedTrackPathPlanner(policy: \Tests\Support\Config\FixedLongNameConfig::policy('refuse'), resultHandler: self::createStub(\App\Core\Utils\ResultHandler::class));
        $source = '/source/' . str_repeat('a', 250) . '.mkv';

        $audio = $planner->plan($source, '/output', [$this->track()], false, false);
        $video = $planner->plan($source, '/output', [], true, false);

        self::assertTrue($audio->isFailure());
        self::assertStringContainsString('The name needs 257 UTF-8 bytes', $audio->getMessage());
        self::assertTrue($video->isFailure());
        self::assertStringContainsString('The name needs 270 UTF-8 bytes', $video->getMessage());
    }
}
