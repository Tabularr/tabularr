<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Extraction\EmbeddedText;

use App\Config\SettingsRegistry;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextCache;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextExtractionLauncher;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextKey;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextManifest;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextState;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextStore;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextTrack;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextTrackKind;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Covers {@see EmbeddedTextCache} over a real store, with the detached spawn replaced by a
 * launcher that counts the extractions it was asked to start.
 */
final class EmbeddedTextCacheTest extends TestCase
{
    use AssertsResults;
    use CreatesTemporaryDirectories;

    private EmbeddedTextStore $store;
    private string $video;
    private EmbeddedTextKey $originalKey;

    /** @var list<string> entry names the launcher was asked to extract */
    private array $launched = [];

    private bool $launchFails = false;

    protected function setUp(): void
    {
        $this->store = new EmbeddedTextStore($this->createTemporaryDirectory('etcache'));
        $this->video = $this->createTemporaryFile('etvideo', 'Movie.mkv');
        file_put_contents($this->video, 'video bytes');
        $key = EmbeddedTextKey::forFile(8, $this->video);
        self::assertNotNull($key);
        $this->originalKey = $key;
    }

    public function testAnUnreadableVideoFailsWithoutStartingAnything(): void
    {
        $lookup = $this->cache()->lookup(8, $this->video . '.missing');

        self::assertSame(EmbeddedTextState::Failed, $lookup->state);
        self::assertNull($lookup->key);
        self::assertSame([], $this->launched);
    }

    public function testAFirstLookupStartsAnExtractionAndIsPending(): void
    {
        $lookup = $this->cache()->lookup(8, $this->video);

        self::assertSame(EmbeddedTextState::Pending, $lookup->state);
        self::assertSame([$this->key()->directoryName()], $this->launched);
        self::assertSame($this->video, $this->store->readRequest($this->key(), $jsonProblem)['video_path'] ?? null);
    }

    public function testASecondLookupJoinsTheExtractionThatIsStarting(): void
    {
        $cache = $this->cache();
        $cache->lookup(8, $this->video);

        $lookup = $cache->lookup(8, $this->video);

        self::assertSame(EmbeddedTextState::Pending, $lookup->state);
        self::assertCount(1, $this->launched);
    }

    public function testALookupJoinsARunningExtraction(): void
    {
        $lock = $this->store->tryLock($this->key());
        self::assertNotNull($lock);

        $lookup = $this->cache()->lookup(8, $this->video);
        $this->store->unlock($lock);

        self::assertSame(EmbeddedTextState::Pending, $lookup->state);
        self::assertSame([], $this->launched);
    }

    public function testARequestWhoseWorkerNeverStartedIsStartedAgainAfterTheGracePeriod(): void
    {
        self::assertSucceeded($this->store->writeRequest($this->key(), $this->video));
        $this->age('request.json', SettingsRegistry::EMBEDDED_TEXT_START_GRACE_SECONDS + 1);

        $lookup = $this->cache()->lookup(8, $this->video);

        self::assertSame(EmbeddedTextState::Pending, $lookup->state);
        self::assertCount(1, $this->launched);
    }

    public function testAFinishedExtractionIsReadyAndMarkedUsed(): void
    {
        $manifest = EmbeddedTextManifest::fromExtraction($this->key(), [
            new EmbeddedTextTrack(2, '5', 'S_TEXT/UTF8', EmbeddedTextTrackKind::Text, 't2.srt', 'srt'),
        ], 1);
        self::assertSucceeded($this->store->writeManifest($manifest));
        $this->age('manifest.json', 3600);

        $lookup = $this->cache()->lookup(8, $this->video);

        self::assertSame(EmbeddedTextState::Ready, $lookup->state);
        self::assertEquals($manifest, $lookup->manifest);
        self::assertGreaterThan(time() - 60, $this->store->lastUsed($this->key()));
        self::assertSame([], $this->launched);
    }

    public function testReadyAnswersAFinishedExtractionAndNeverStartsOne(): void
    {
        $cache = $this->cache();

        self::assertNull($cache->ready(8, $this->video));
        self::assertNull($cache->ready(8, $this->video . '.missing'));
        self::assertSame([], $this->launched);
        self::assertNull($this->store->readRequest($this->key(), $jsonProblem));

        $manifest = EmbeddedTextManifest::fromExtraction($this->key(), [], 1);
        self::assertSucceeded($this->store->writeManifest($manifest));

        self::assertEquals($manifest, $cache->ready(8, $this->video));
        self::assertSame([], $this->launched);
    }

    public function testATrackPathAndAKeptStreamPathAreInTheEntry(): void
    {
        $track = new EmbeddedTextTrack(4, '5', 'S_HDMV/PGS', EmbeddedTextTrackKind::Timing, 't4.timing.json', 'sup', 't4.sup');
        $manifest = EmbeddedTextManifest::fromExtraction($this->key(), [$track], 1);
        $entry = $this->store->entryDirectory($this->key()) . DIRECTORY_SEPARATOR;

        self::assertSame($entry . 't4.timing.json', $this->cache()->trackPath($manifest, $track));
        self::assertSame($entry . 't4.sup', $this->cache()->imagePath($manifest, $track));
    }

    public function testARecentFailureIsReportedWithoutARetry(): void
    {
        self::assertSucceeded($this->store->recordFailure($this->key(), 'The video cannot be read.'));

        $lookup = $this->cache()->lookup(8, $this->video);

        self::assertSame(EmbeddedTextState::Failed, $lookup->state);
        self::assertSame('The video cannot be read.', $lookup->reason);
        self::assertSame([], $this->launched);
    }

    public function testAnOldFailureIsRetried(): void
    {
        self::assertSucceeded($this->store->recordFailure($this->key(), 'The video cannot be read.'));
        $this->age('failure.json', SettingsRegistry::EMBEDDED_TEXT_FAILURE_RETRY_SECONDS + 1);

        $lookup = $this->cache()->lookup(8, $this->video);

        self::assertSame(EmbeddedTextState::Pending, $lookup->state);
        self::assertCount(1, $this->launched);
    }

    /**
     * A video whose extractions keep failing is not read again for a caller that asks for no retry,
     * however old the failure is, while a person who opens the subtitle has it tried again.
     */
    public function testAFailureThatWillNotChangeIsRetriedOnlyForACallerThatAsksForIt(): void
    {
        $old = SettingsRegistry::EMBEDDED_TEXT_FAILURE_RETRY_SECONDS + 1;
        self::assertSucceeded($this->store->recordFailure($this->key(), 'The subtitles could not be read from the video.', EmbeddedTextCache::LASTING_ATTEMPTS));
        self::assertTrue($this->cache()->lookup(8, $this->video)->lasting);
        $this->age('failure.json', $old);

        $lookup = $this->cache()->lookup(8, $this->video, retriesLasting: false);
        self::assertSame([EmbeddedTextState::Failed, true, []], [$lookup->state, $lookup->lasting, $this->launched]);
        self::assertSame(EmbeddedTextState::Pending, $this->cache()->lookup(8, $this->video)->state);

        self::assertSucceeded($this->store->recordFailure($this->key(), 'The subtitles could not be read from the video.', EmbeddedTextCache::LASTING_ATTEMPTS - 1));
        self::assertFalse($this->cache()->lookup(8, $this->video, retriesLasting: false)->lasting, 'One failure may pass.');
        $this->age('failure.json', $old);
        $this->age('request.json', $old);
        self::assertSame(EmbeddedTextState::Pending, $this->cache()->lookup(8, $this->video, retriesLasting: false)->state);
    }

    public function testASpawnThatFailsIsRecordedAsAFailure(): void
    {
        $this->launchFails = true;

        $lookup = $this->cache()->lookup(8, $this->video);

        self::assertSame(EmbeddedTextState::Failed, $lookup->state);
        self::assertSame('The subtitle extraction could not start.', $this->store->readFailure($this->key(), $jsonProblem)['reason'] ?? null);
    }

    public function testAChangedVideoIsExtractedAgainUnderItsNewKey(): void
    {
        self::assertSucceeded($this->store->writeManifest(EmbeddedTextManifest::fromExtraction($this->key(), [], 1)));
        file_put_contents($this->video, 'different and longer video bytes');

        $lookup = $this->cache()->lookup(8, $this->video);

        self::assertSame(EmbeddedTextState::Pending, $lookup->state);
        self::assertNotNull($lookup->key);
        self::assertFalse($lookup->key->equals($this->key()), 'The old entry is not the one served.');
        self::assertSame([$lookup->key->directoryName()], $this->launched);
    }

    private function cache(): EmbeddedTextCache
    {
        $logger = self::createStub(LoggerInterface::class);
        $launcher = self::createStub(EmbeddedTextExtractionLauncher::class);
        $launcher->method('launch')->willReturnCallback(function (EmbeddedTextKey $key): Result {
            $this->launched[] = $key->directoryName();

            return $this->launchFails ? Result::commandFailure('spawn refused') : Result::success();
        });

        return new EmbeddedTextCache($this->store, $launcher, new ResultHandler($logger), $logger);
    }

    /** The key of the video as `setUp()` wrote it. */
    private function key(): EmbeddedTextKey
    {
        return $this->originalKey;
    }

    private function age(string $file, int $seconds): void
    {
        touch($this->store->entryDirectory($this->key()) . DIRECTORY_SEPARATOR . $file, time() - $seconds);
    }
}
