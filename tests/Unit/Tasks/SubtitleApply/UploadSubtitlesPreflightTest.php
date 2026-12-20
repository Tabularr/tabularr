<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\SubtitleApply;

use App\Config\AppDataRoot;
use App\Core\Files\UploadStaging;
use App\Core\Files\WritePolicy;
use App\Core\Files\WriteRefusal;
use App\Core\Files\WriteVerdict;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Models\ResultSubtype;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Access\LibraryPathGuard;
use App\Library\Files\DeleteReason;
use App\Library\Files\LiveFileFinder;
use App\Library\Files\MediaFileEventRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Libraries\LibraryRepository;
use App\Library\Models\MediaFile;
use App\MediaProcessing\Subtitles\Received\ReceivedSubtitleStaging;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\SubtitleApply\UploadSubtitlesPreflight;
use App\Tasks\User\Subtitles\UploadSubtitles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Files\FileLookup;
use Tests\Support\Files\FileRowLookup;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TitleTagPolicyFixture;

/** The Upload action's check and launch over real staging, with the video lookup stubbed. */
final class UploadSubtitlesPreflightTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use AssertsResults;

    /** The safety policies of a test that has one, set before the subject is built. */
    private ?\App\Library\TitleTags\TitleTagPolicyService $titleTagPolicies = null;

    private const string SESSION = 'upload-preflight-test';

    private ReceivedSubtitleStaging $staging;

    private string $receivedId = '';

    private string|false $previousDataRoot;
    /** @var array{deleted_at: ?string, file_path: string}|null */
    private ?array $video = null;
    /** @var Result<never>|null The answer of a read of the video's row that the database did not give. */
    private ?Result $videoRead = null;
    /** The live video that took the place of the plan's video, where one did. */
    private ?MediaFile $replacement = null;
    private bool $insideLibrary = true;
    private bool $writable = true;
    private bool $registered = true;

    protected function setUp(): void
    {
        $this->previousDataRoot = getenv(AppDataRoot::ENV_VAR);
        $root = $this->createTemporaryDirectory('upload-preflight');
        putenv(AppDataRoot::ENV_VAR . '=' . $root . '/data');
        AppDataRoot::resetForTests();
        $logger = self::createStub(LoggerInterface::class);
        $this->staging = new ReceivedSubtitleStaging(new UploadStaging($logger, \Tests\Support\FileTransferFactory::sameDevice()), $logger);
    }

    protected function tearDown(): void
    {
        unset($this->staging);
        gc_collect_cycles();
        AppDataRoot::resetForTests();
        putenv($this->previousDataRoot === false ? AppDataRoot::ENV_VAR : AppDataRoot::ENV_VAR . '=' . $this->previousDataRoot);
    }

    public function testAnEntryWhoseVideoIsNoLongerIndexedIsRefusedForAFreshReview(): void
    {
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::never())->method('launch');
        $preflight = $this->preflight($handler);
        $plan = $this->plan();

        $check = $preflight->route($plan, self::SESSION);
        $applied = $preflight->apply($plan, self::SESSION);

        $refused = [['key' => 'received:' . $this->receivedId, 'reason' => 'Its video changed after analysis. Analyze the subtitle again.']];
        self::assertTrue($check->isSuccess(), $check->getMessage());
        self::assertSame(['routes' => [], 'refused' => $refused, 'unchanged' => []], $check->getValue()->toArray(), 'The check names the entry and why, for step 2.');
        self::assertTrue($applied->isSuccess(), $applied->getMessage());
        self::assertFalse($applied->getValue()->launchedAny());
        self::assertTrue($this->staging->findForSession(self::SESSION, $this->receivedId)->isSuccess(), 'A refused file stays staged.');
    }

    /**
     * A read of the video's row that the database did not answer refuses the entry with that
     * reason, so the person is not told to analyze a subtitle again whose video did not change.
     */
    public function testAnEntryWhoseVideoTheDatabaseDoesNotAnswerAboutIsRefused(): void
    {
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::never())->method('launch');
        $preflight = $this->preflight($handler);
        $plan = $this->plan();
        $this->video = ['deleted_at' => null, 'file_path' => $plan['entries'][0]['video_path']];
        $this->videoRead = FileRowLookup::failed();

        $check = $preflight->route($plan, self::SESSION);

        $refused = [['key' => 'received:' . $this->receivedId, 'reason' => 'The database did not answer about its video, so the subtitle was not uploaded.']];
        self::assertTrue($check->isSuccess(), $check->getMessage());
        self::assertSame(['routes' => [], 'refused' => $refused, 'unchanged' => []], $check->getValue()->toArray());
    }

    /**
     * A run or a media manager can replace the video while the review is open. The subtitle goes
     * beside the new one while its name is the reviewed one, and is refused when the name is another,
     * because the subtitle takes its name from its video.
     */
    public function testAnEntryGoesOnWithTheVideoThatTookThePlaceOfItsOwn(): void
    {
        $plan = $this->plan();
        $folder = dirname($plan['entries'][0]['video_path']);
        $this->video = ['deleted_at' => '2026-12-20 10:00:00', 'file_path' => $folder . '/Episode.avi'];
        $preflight = $this->preflight(self::createStub(TaskHandler::class));
        $plan['entries'][0]['video_path'] = $folder . '/Episode.avi';

        $this->replacement = self::videoFile(21, $folder . '/Episode.mkv');
        $same = $preflight->route($plan, self::SESSION)->getValue();
        $this->replacement = self::videoFile(22, $folder . '/Episode 2160p.mkv');
        $other = $preflight->route($plan, self::SESSION)->getValue();

        self::assertSame([], $same->refused);
        $entries = $same->routes[0]->plan['entries'] ?? null;
        self::assertIsArray($entries);
        self::assertEquals([['video_id' => 21, 'video_path' => $folder . '/Episode.mkv'] + $plan['entries'][0]], $entries);
        self::assertSame([], $other->routes);
        self::assertSame(['Its video was replaced by a file with another name. Check the new name of the subtitle, then upload it again.'], array_column($other->refused, 'reason'));
    }

    /** @return iterable<string, array{string, string, bool, string}> */
    public static function acceptedFormats(): iterable
    {
        foreach (['srt', 'ass', 'ssa', 'vtt'] as $format) {
            foreach (['skip', 'replace', 'keep_both'] as $conflict) {
                yield $format . ' ' . $conflict => [$format, $format, false, $conflict];
            }
        }
        foreach (['ass', 'ssa', 'vtt'] as $format) {
            yield $format . ' converted' => [$format, 'srt', true, 'replace'];
        }
    }

    #[DataProvider('acceptedFormats')]
    public function testAcceptedFormatsKeepTheReviewedPlan(string $source, string $target, bool $convert, string $conflict): void
    {
        $raw = $this->plan($source);
        $entry = &$raw['entries'][0];
        $entry['target_name'] = 'Episode.pt-BR.' . $target;
        $entry['convert_to_srt'] = $convert;
        $entry['on_conflict'] = $conflict;
        $this->video = ['deleted_at' => null, 'file_path' => $entry['video_path']];
        file_put_contents(dirname($entry['video_path']) . '/' . $entry['target_name'], 'existing subtitle');
        $raw['ask_connections_to_rescan'] = true;
        $raw['ask_connections_to_rescan'] = true;
        $result = $this->preflight(self::createStub(TaskHandler::class))->route($raw, self::SESSION);
        $routing = self::assertSucceeded($result);
        self::assertSame([
            true, [], ['received:' . $this->receivedId], 1,
            ['version' => 1, 'entries' => [$entry], 'ask_connections_to_rescan' => true],
        ], [$result->isSuccess(), $routing->refused, $routing->routes[0]->sourceKeys,
            $routing->routes[0]->targetCount, $routing->routes[0]->plan]);
    }

    /** A replace of a protected subtitle is refused before the upload starts, and Keep Both is not. */
    public function testAReplaceOfAProtectedSubtitleIsRefused(): void
    {
        $raw = $this->plan();
        $entry = &$raw['entries'][0];
        $entry['on_conflict'] = 'replace';
        $this->video = ['deleted_at' => null, 'file_path' => $entry['video_path']];
        $taken = dirname($entry['video_path']) . '/' . $entry['target_name'];
        file_put_contents($taken, 'existing subtitle');
        $fixture = new TitleTagPolicyFixture();
        $fixture->protect($taken);
        $this->titleTagPolicies = $fixture->service;

        $refused = self::assertSucceeded($this->preflight(self::createStub(TaskHandler::class))->route($raw, self::SESSION))->refused;
        self::assertSame([['key' => 'received:' . $this->receivedId, 'reason' => 'The safety policy "Keep it" protects the file it would replace.']], $refused);

        $entry['on_conflict'] = 'keep_both';
        self::assertSame([], self::assertSucceeded($this->preflight(self::createStub(TaskHandler::class))->route($raw, self::SESSION))->refused);
    }

    /** @return iterable<string, array{string, string}> */
    public static function staleEntries(): iterable
    {
        foreach (['session', 'name', 'size', 'incomplete', 'missing'] as $case) {
            yield $case => [$case, 'The received subtitle is missing or still transferring.'];
        }
        yield 'hash' => ['hash', 'The received subtitle changed after analysis. Analyze it again.'];
        foreach (['deleted', 'renamed', 'video missing'] as $case) {
            yield $case => [$case, 'Its video changed after analysis. Analyze the subtitle again.'];
        }
        foreach (['outside', 'read only'] as $case) {
            yield $case => [$case, 'The video folder cannot receive a subtitle.'];
        }
    }

    #[DataProvider('staleEntries')]
    public function testStaleEntriesNeverLaunch(string $case, string $reason): void
    {
        $raw = $this->plan();
        $entry = &$raw['entries'][0];
        $this->video = ['deleted_at' => null, 'file_path' => $entry['video_path']];
        $found = $this->staging->findForSession(self::SESSION, $this->receivedId)->getValue();
        match ($case) {
            'session' => $entry['session_key'] = str_repeat('0', 32),
            'name' => $entry['source_name'] = 'Other.en.srt',
            'size' => $entry['source_size']++,
            'incomplete' => file_put_contents($this->staging->pathFor($found), ''),
            'missing' => unlink($this->staging->pathFor($found)),
            'hash' => $entry['source_sha256'] = str_repeat('0', 64),
            'deleted' => $this->video['deleted_at'] = '2026-10-07',
            'renamed' => $this->video['file_path'] = 'elsewhere.mkv',
            'video missing' => unlink($entry['video_path']),
            'outside' => $this->insideLibrary = false,
            'read only' => $this->writable = false,
            default => self::fail('Unknown stale entry case.'),
        };
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::never())->method('launch');
        $result = $this->preflight($handler)->apply($raw, self::SESSION);
        self::assertSame(
            [true, [], [['key' => 'received:' . $this->receivedId, 'reason' => $reason]]],
            [$result->isSuccess(), $result->getValue()->routes, $result->getValue()->refused],
        );
    }

    public function testAnUnavailableUploadTaskIsADependencyFailure(): void
    {
        $raw = $this->plan();
        $this->video = ['deleted_at' => null, 'file_path' => $raw['entries'][0]['video_path']];
        $this->registered = false;
        $result = $this->preflight(self::createStub(TaskHandler::class))->route($raw, self::SESSION);
        self::assertSame([true, NameMark::fromStars('*Upload Subtitles* is not available.')], [$result->isSubtype(ResultSubtype::DependencyFailure), $result->getMessage()]);
    }

    /** @return iterable<string, array{string}> */
    public static function launchOutcomes(): iterable
    {
        foreach (['failure', 'noop', 'array', 'scalar'] as $outcome) {
            yield $outcome => [$outcome];
        }
    }

    #[DataProvider('launchOutcomes')]
    public function testLaunchReturnsTheJobOrTheFailure(string $outcome): void
    {
        $raw = $this->plan();
        $this->video = ['deleted_at' => null, 'file_path' => $raw['entries'][0]['video_path']];
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::once())->method('launch')->with([
            'task_key' => TaskKeys::of(UploadSubtitles::class),
            'plan' => ['version' => 1, 'entries' => $raw['entries'], 'ask_connections_to_rescan' => false],
            'trigger_source' => 'manual',
        ])->willReturn(match ($outcome) {
            'failure' => Result::commandFailure('Launch refused.'),
            'noop' => Result::noOp('Launch refused.'),
            'array' => Result::successWithArray([7 => 'job']),
            'scalar' => Result::successWithInt(71),
            default => self::fail('Unknown launch outcome.'),
        });
        $route = $this->preflight($handler)->apply($raw, self::SESSION)->getValue()->routes[0];
        self::assertSame(match ($outcome) {
            'failure', 'noop' => [null, 'Launch refused.'],
            'array' => [['7' => 'job'], ''],
            default => [['value' => 71], ''],
        }, [$route->job, $route->error]);
    }

    public function testARefusedEntryDoesNotPreventTheAcceptedEntryFromLaunching(): void
    {
        $raw = $this->plan();
        $this->video = ['deleted_at' => null, 'file_path' => $raw['entries'][0]['video_path']];
        $bad = $raw['entries'][0];
        $bad['received_id'] = str_repeat('0', 32);
        $bad['target_name'] = 'Episode.fr.srt';
        array_unshift($raw['entries'], $bad);
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::once())->method('launch')->with([
            'task_key' => TaskKeys::of(UploadSubtitles::class),
            'plan' => ['version' => 1, 'entries' => [$raw['entries'][1]], 'ask_connections_to_rescan' => false],
            'trigger_source' => 'manual',
        ])->willReturn(Result::successWithArray(['job_id' => 71]));
        $routing = $this->preflight($handler)->apply($raw, self::SESSION)->getValue();
        self::assertSame(
            [['received:' . $this->receivedId], [['key' => 'received:' . $bad['received_id'],
                'reason' => 'The received subtitle is missing or still transferring.']]],
            [$routing->routes[0]->sourceKeys, $routing->refused],
        );
    }

    public function testTwoUploadsCannotShareOneDestination(): void
    {
        $raw = $this->plan();
        $raw['entries'][] = $raw['entries'][0];
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::never())->method('launch');
        $result = $this->preflight($handler)->apply($raw, self::SESSION);
        self::assertSame([true, 'Two received subtitles have the same destination.'], [$result->isFailure(), $result->getMessage()]);
    }

    public function testAPlanThatDoesNotParseIsAFailure(): void
    {
        $result = $this->preflight(self::createStub(TaskHandler::class))->route(['version' => 1, 'entries' => []], self::SESSION);

        self::assertTrue($result->isFailure());
    }

    /**
     * An Upload plan for one staged file, beside a video the library no longer lists.
     *
     * @return array{version: int, entries: list<array{received_id: string, session_key: string, source_name: string, source_size: int, source_sha256: string, video_id: int, video_path: string, target_name: string, convert_to_srt: bool, on_conflict: string}>}
     */
    private function plan(string $format = 'srt'): array
    {
        $contents = "1\n00:00:01,000 --> 00:00:02,000\nHello.\n";
        $created = $this->staging->create(self::SESSION, 'Episode.en.' . $format, strlen($contents), null);
        self::assertTrue($created->isSuccess(), $created->getMessage());
        $received = $created->getValue();
        $this->receivedId = $received->id;
        $stream = fopen('php://memory', 'r+b');
        self::assertIsResource($stream);
        fwrite($stream, $contents);
        rewind($stream);
        self::assertTrue($this->staging->append(self::SESSION, $received->id, 0, $stream, hash('crc32b', $contents), strlen($contents))->isSuccess());
        fclose($stream);

        $video = $this->createTemporaryDirectory('renamed-video') . '/Episode.mkv';
        file_put_contents($video, 'video');

        return ['version' => 1, 'entries' => [[
            'received_id' => $received->id, 'session_key' => $received->sessionKey,
            'source_name' => $received->name, 'source_size' => $received->size,
            'source_sha256' => hash('sha256', $contents), 'video_id' => 8,
            'video_path' => $video, 'target_name' => 'Episode.en.' . $format,
            'convert_to_srt' => false, 'on_conflict' => 'skip',
        ]]];
    }

    private static function videoFile(int $id, string $path, ?string $deletedAt = null): MediaFile
    {
        return new MediaFile(
            id: $id,
            mediaItemId: 1,
            libraryId: 1,
            filePath: $path,
            filename: basename($path),
            fileExtension: 'mkv',
            fileSize: 5,
            edgeHash: null,
            fileMtime: 0,
            deletedAt: $deletedAt,
            deletedReason: $deletedAt === null ? null : DeleteReason::PROCESSED,
            createdAt: '',
        );
    }

    private function preflight(TaskHandler $handler): UploadSubtitlesPreflight
    {
        $logger = self::createStub(LoggerInterface::class);
        $mediaFiles = self::createStub(MediaFileRepository::class);
        $mediaFiles->method('findMediaFileById')->willReturnCallback(fn(): Result => $this->videoRead ?? FileRowLookup::found($this->video));
        $registry = self::createStub(TaskRegistry::class);
        $registry->method('forClass')->willReturn($this->registered ? (new TaskRegistry())->forClass(UploadSubtitles::class) : null);
        $libraries = self::createStub(LibraryRepository::class);
        $libraries->method('listPathStrings')->willReturn(Result::successWithArray(
            $this->insideLibrary && $this->video !== null ? [dirname($this->video['file_path'])] : [],
        ));
        $policy = self::createStub(WritePolicy::class);
        $policy->method('verdictFor')->willReturn($this->writable
            ? WriteVerdict::allowed()
            : WriteVerdict::refused(WriteRefusal::LibraryReadOnly, 'Read only.'));

        // The plan's video is row 8, which is gone once another one took its place.
        $mediaFiles->method('findFileById')->willReturnCallback(FileLookup::answering(fn(int $id): ?MediaFile => match (true) {
            $this->replacement === null => null,
            $id === 8 => self::videoFile(8, '/where/it/was.avi', '2026-12-20 10:00:00'),
            default => $this->replacement,
        }));
        $events = self::createStub(MediaFileEventRepository::class);
        $events->method('findForwardReplacement')->willReturnCallback(fn(): Result => Result::successWithNullableInt($this->replacement?->id));

        return new UploadSubtitlesPreflight(
            $this->staging,
            $mediaFiles,
            new LibraryPathGuard($libraries, $logger, new ResultHandler($logger)),
            $policy,
            $registry,
            $handler,
            new ResultHandler($logger),
            $logger,
            namePolicy: \Tests\Support\Config\FixedLongNameConfig::policy(),
            titleTagPolicies: $this->titleTagPolicies ?? TitleTagPolicyFixture::unprotected(),
            liveFiles: new LiveFileFinder($mediaFiles, $events, $logger),
        );
    }
}
