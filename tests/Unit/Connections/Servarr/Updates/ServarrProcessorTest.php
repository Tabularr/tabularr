<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Updates;

use App\Connections\Servarr\Clients\ServarrFilesClient;
use App\Connections\Servarr\Clients\ServarrLanguageClient;
use App\Connections\Servarr\Models\ServarrApiFile;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrQualityProfile;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Connections\Servarr\Resolution\ServarrTitleHolder;
use App\Connections\Servarr\Resolution\ServarrTitleResolver;
use App\Connections\Servarr\Services\ServarrContextProcessor;
use App\Connections\Servarr\Services\ServarrCustomFormatProcessor;
use App\Connections\Servarr\Updates\LidarrUpdateProcessor;
use App\Connections\Servarr\Updates\ServarrCommandProcessor;
use App\Connections\Servarr\Updates\ServarrFileEditorProcessor;
use App\Connections\Servarr\Updates\ServarrFolderRenameProcessor;
use App\Connections\Servarr\Updates\ServarrProcessor;
use App\Connections\Servarr\Updates\ServarrTagProcessor;
use App\Connections\Servarr\Updates\TitlesKeptFromTheirFolder;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaManager\MediaManagerNoItemReason;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\UnbrokenTimes;
use Tests\Support\Connections\Servarr\NoOwedPathSender;

/** Pins the resolver guards and action delegation, including connection-scoped folder moves. */
#[AllowMockObjectsWithoutExpectations]
final class ServarrProcessorTest extends TestCase
{
    private const string TITLE_PATH = '/media/Movies/Film {tmdb-123}';

    private ServarrContextProcessor&Stub $contextProcessor;
    private ServarrLanguageClient&Stub $languageClient;
    private ServarrTitleResolver&MockObject $titleResolver;
    private ServarrCommandProcessor&MockObject $commandProcessor;
    private ServarrTagProcessor&MockObject $tagProcessor;
    private ServarrFolderRenameProcessor&MockObject $folderRenameProcessor;
    private ServarrCustomFormatProcessor&Stub $customFormatProcessor;
    private ServarrFilesClient&MockObject $filesClient;
    private ServarrFileEditorProcessor&MockObject $fileEditorProcessor;
    private MediaManagerSatelliteRepository&MockObject $mediaRepository;
    private LidarrUpdateProcessor&MockObject $lidarrUpdateProcessor;
    private ResultHandler&Stub $resultHandler;
    private ServarrTitleHolder&Stub $titleHolder;
    private NoOwedPathSender $owedPaths;

    private ServarrContext $context;

    protected function setUp(): void
    {
        $this->contextProcessor = self::createStub(ServarrContextProcessor::class);
        $this->languageClient = self::createStub(ServarrLanguageClient::class);
        $this->titleResolver = $this->createMock(ServarrTitleResolver::class);
        $this->commandProcessor = $this->createMock(ServarrCommandProcessor::class);
        $this->tagProcessor = $this->createMock(ServarrTagProcessor::class);
        $this->folderRenameProcessor = $this->createMock(ServarrFolderRenameProcessor::class);
        $this->customFormatProcessor = self::createStub(ServarrCustomFormatProcessor::class);
        $this->filesClient = $this->createMock(ServarrFilesClient::class);
        $this->fileEditorProcessor = $this->createMock(ServarrFileEditorProcessor::class);
        $this->mediaRepository = $this->createMock(MediaManagerSatelliteRepository::class);
        $this->lidarrUpdateProcessor = $this->createMock(LidarrUpdateProcessor::class);
        $this->resultHandler = self::createStub(ResultHandler::class);
        $this->titleHolder = self::createStub(ServarrTitleHolder::class);
        $this->owedPaths = new NoOwedPathSender();
        $this->titleHolder->method('readHeldItem')->willReturn(Result::successWithArray(['id' => 55, 'path' => '/old']));

        $meta = ServarrTypeMeta::forType('radarr');
        self::assertNotNull($meta);
        $this->context = new ServarrContext(
            $meta,
            self::TITLE_PATH,
            'http://host',
            'k',
            7,
            scanRequests: \App\Connections\Registry\ScanRequests::All,
        );
    }

    public function testLanguageIdsAreWhatTheConnectionHoldingThePathLists(): void
    {
        $this->contextProcessor->method('create')->willReturnCallback(fn(string $path): ?ServarrContext => $path === self::TITLE_PATH ? $this->context : null);
        $this->languageClient->method('listLanguageNames')->willReturnCallback(fn(ServarrContext $context): Result => $context === $this->context
            ? Result::successWithArray([1 => 'English', 58 => 'Irish'])
            : Result::dependencyFailure('no answer'));
        $processor = $this->build();

        self::assertSame([1 => 'English', 58 => 'Irish'], $processor->languageIds(self::TITLE_PATH));
        self::assertNull($processor->languageIds('/elsewhere'));
    }

    public function testLanguageIdsAreNullWhenTheConnectionDoesNotAnswer(): void
    {
        $this->contextProcessor->method('create')->willReturn($this->context);
        $this->languageClient->method('listLanguageNames')->willReturn(Result::dependencyFailure('no answer'));

        self::assertNull($this->build()->languageIds(self::TITLE_PATH));
    }

    private ?TitlesKeptFromTheirFolder $keptTitles = null;

    private function build(?LoggerInterface $logger = null, ?ServarrTitleResolver $resolver = null, ?ServarrTitleHolder $holder = null, ?\App\Connections\Registry\ConnectionRunWatch $runWatch = null): ServarrProcessor
    {
        return new ServarrProcessor(
            $logger ?? self::createStub(LoggerInterface::class),
            $this->contextProcessor,
            $resolver ?? $this->titleResolver,
            $this->commandProcessor,
            $this->tagProcessor,
            $this->folderRenameProcessor,
            $this->customFormatProcessor,
            $this->filesClient,
            $this->fileEditorProcessor,
            $this->mediaRepository,
            $this->lidarrUpdateProcessor,
            $this->resultHandler,
            $holder ?? $this->titleHolder,
            $this->owedPaths,
            $this->languageClient,
            $runWatch,
            $this->keptTitles,
        );
    }

    /**
     * A run watch over a Radarr connection named Lab Radarr, which the connection monitor holds
     * unavailable when `$held`.
     */
    private function runWatch(bool $held): \App\Connections\Registry\ConnectionRunWatch
    {
        $connection = new \App\Connections\Registry\Connection('radarr_lab', 'Lab Radarr', 'radarr', true, '192.168.1.201', 7878, false, '', 'k', '');
        $registry = self::createStub(\App\Connections\Registry\ConnectionRegistry::class);
        $registry->method('getConnection')->willReturnCallback(static fn(string $key): ?\App\Connections\Registry\Connection => $key === 'radarr_lab' ? $connection : null);
        $outages = $held ? ['radarr_lab' => new \App\Connections\Registry\ConnectionOutage('2026-12-10 16:46:39', '')] : [];

        return new \App\Connections\Registry\ConnectionRunWatch(
            \Tests\Support\Connections\ConnectionReaches::with(self::createStub(\App\Connections\Registry\ConnectionHealthLedger::class), self::createStub(\App\Config\Config::class), $outages),
            $registry,
        );
    }

    public function testARunAsksARadarrTheMonitorHoldsNothingAndTheTitleSaysWhy(): void
    {
        $this->context = new ServarrContext($this->context->getMeta(), self::TITLE_PATH, 'http://host', 'k', 7, 'Lab Radarr', scanRequests: \App\Connections\Registry\ScanRequests::All, connectionKey: 'radarr_lab');
        $this->contextProcessor->method('create')->willReturn($this->context);
        $this->titleResolver->expects(self::never())->method('resolve');
        $this->commandProcessor->expects(self::never())->method('sendRescanCommand');
        $watch = $this->runWatch(held: true);
        $watch->begin();
        $processor = $this->build(runWatch: $watch);

        self::assertFalse($processor->rescan(self::TITLE_PATH));
        $resolved = $processor->resolveTitle(self::TITLE_PATH);

        self::assertTrue($resolved->isFailure());
        self::assertSame(UnbrokenTimes::in('Lab Radarr has been unavailable since 2026-12-10 16:46:39.'), $resolved->getMessage());
        self::assertStringStartsWith(UnbrokenTimes::in('Lab Radarr was left out, so it was not told about the changes, because it has been unavailable since 2026-12-10 16:46:39.'), $watch->sentences());
    }

    /** The reads the file tasks make of a held Radarr ask nothing, and a write says why in its title's line. */
    public function testARunReadsNothingFromARadarrTheMonitorHolds(): void
    {
        $this->context = new ServarrContext($this->context->getMeta(), self::TITLE_PATH, 'http://host', 'k', 7, 'Lab Radarr', scanRequests: \App\Connections\Registry\ScanRequests::All, connectionKey: 'radarr_lab');
        $this->contextProcessor->method('create')->willReturn($this->context);
        $this->titleResolver->expects(self::never())->method('resolve');
        $this->filesClient->expects(self::never())->method('getFiles');
        $this->tagProcessor->expects(self::never())->method('addTag');
        $watch = $this->runWatch(held: true);
        $watch->begin();
        $processor = $this->build(runWatch: $watch);

        self::assertNull($processor->getEpisodeFilesCustomFormatScores(self::TITLE_PATH));
        self::assertNull($processor->getFilesByTitlePath(self::TITLE_PATH));
        self::assertNull($processor->languageIds(self::TITLE_PATH));
        $known = $processor->getKnownFilePathsByTitlePath(self::TITLE_PATH);
        self::assertTrue($known->isFailure());
        self::assertSame(UnbrokenTimes::in('Lab Radarr has been unavailable since 2026-12-10 16:46:39.'), $known->getMessage());
        $tagged = $processor->addTag(self::TITLE_PATH, 'web-dl');
        self::assertTrue($tagged->isFailure());
        self::assertSame(\App\Core\Models\LogLevel::Debug, $tagged->getLogLevel(), 'The closing line names the connection, so no title adds an Events row.');
        self::assertSame(UnbrokenTimes::in('Lab Radarr has been unavailable since 2026-12-10 16:46:39.'), $tagged->getMessage());
    }

    public function testARunAsksARadarrThatDidNotAnswerNothingMore(): void
    {
        $this->context = new ServarrContext($this->context->getMeta(), self::TITLE_PATH, 'http://host', 'k', 7, 'Lab Radarr', scanRequests: \App\Connections\Registry\ScanRequests::All, connectionKey: 'radarr_lab');
        $this->withResolvedItem(88);
        $watch = $this->runWatch(held: false);
        $watch->begin();
        // The client tells the watch through the shared tracker when the command is refused.
        $tracker = new \App\Connections\Servarr\Clients\ServarrFetchFailureTracker($watch);
        $this->commandProcessor->expects(self::once())->method('sendRescanCommand')->willReturnCallback(function () use ($tracker): bool {
            $tracker->connectionFailed($this->context, \App\Connections\Registry\ConnectionFailure::Refused);

            return false;
        });
        $processor = $this->build(runWatch: $watch);

        self::assertFalse($processor->rescan(self::TITLE_PATH));
        self::assertFalse($processor->rescan(self::TITLE_PATH), 'The second title asks nothing.');
        self::assertSame('Lab Radarr did not answer, so it was not told about the changes. Nothing is accepting connections at 192.168.1.201:7878.', $watch->sentences());

        $watch->end();
    }

    /** Wire the happy-path guard chain: context resolves, item id resolves. */
    private function withResolvedItem(int $itemId = 55): void
    {
        $this->contextProcessor->method('create')->willReturn($this->context);
        $this->contextProcessor->method('extractExternalId')->willReturn('123');
        $this->titleResolver->method('resolve')->willReturn(Result::successWithArray(['id' => $itemId]));
    }

    /** @return iterable<string, array{string, string}> */
    public static function actionsWithoutTokens(): iterable
    {
        foreach (['sonarr', 'radarr'] as $type) {
            foreach (['rescan', 'resolveTitle', 'addTag', 'removeTag', 'getTags', 'getKnownFilePathsByTitlePath',
                'getFilesByTitlePath', 'editFiles', 'renameTitleDirectory', 'getEpisodeFilesCustomFormatScores', 'getQualityProfile'] as $method) {
                yield $type . '/' . $method => [$type, $method];
            }
        }
    }

    #[DataProvider('actionsWithoutTokens')]
    public function testEveryActionUsesTheStoredIdWithoutAFolderToken(string $type, string $method): void
    {
        $path = '/media/Title Without A Token';
        $meta = ServarrTypeMeta::forType($type);
        self::assertNotNull($meta);
        $this->context = new ServarrContext($meta, $path, 'http://service', 'key', 7, 'Main', scanRequests: \App\Connections\Registry\ScanRequests::All);
        $this->contextProcessor->method('create')->willReturn($this->context);
        $this->contextProcessor->method('extractExternalId')->willReturn(null);
        $this->mediaRepository->expects(self::once())->method('findTitleByPath')->with($path, 7)
            ->willReturn(Result::successWithArray(['id' => 1, 'connection_id' => 7, 'servarr_title_id' => 5]));
        $lookup = $this->createMock(\App\Connections\Servarr\Clients\ServarrLookupClient::class);
        $lookup->expects(self::never())->method('findItemId');
        $http = $this->createMock(\App\Core\Http\HttpClient::class);
        $record = ['id' => 5, 'tvdbId' => 123, 'tmdbId' => 123, 'path' => $path];
        $http->expects(self::once())->method('get')->willReturn([
            'ok' => true, 'status' => 200, 'body' => json_encode($record, JSON_THROW_ON_ERROR), 'error' => null,
        ]);
        $logger = self::createStub(LoggerInterface::class);
        $resolver = new ServarrTitleResolver(
            $this->mediaRepository,
            $this->contextProcessor,
            $lookup,
            new \App\Connections\Servarr\Clients\ServarrItemClient($logger, $http, new \App\Connections\Servarr\Clients\ServarrFetchFailureTracker()),
            self::titlePaths(),
            new ResultHandler($logger),
            new ServarrTitleHolder(new \App\Connections\Servarr\Clients\ServarrItemClient($logger, $http, new \App\Connections\Servarr\Clients\ServarrFetchFailureTracker()), $this->contextProcessor, $this->mediaRepository, new ResultHandler($logger), new NoOwedPathSender()),
        );
        $file = ServarrApiFile::fromApiData(['id' => 1], $meta->idField);
        $profile = ServarrQualityProfile::fromApiData(['name' => 'HD']);
        $scores = ['episode.mkv' => ['totalScore' => 10, 'breakdown' => []]];
        $this->customFormatProcessor->method('getItemFilesCustomFormatScores')->willReturn($scores);
        $this->customFormatProcessor->method('getItemQualityProfile')->willReturn($profile);

        switch ($method) {
            case 'rescan':
                $this->commandProcessor->expects(self::once())->method('sendRescanCommand')->with($this->context, 5, $meta->rescanCommand)->willReturn(true);
                break;
            case 'addTag':
            case 'removeTag':
                $this->tagProcessor->expects(self::once())->method($method)->with($this->context, 5, 'lock')->willReturn(Result::successWithBool(true));
                break;
            case 'getTags':
                $this->tagProcessor->expects(self::once())->method('getTags')->with($this->context, 5)->willReturn([['id' => 9, 'label' => 'lock', 'tag' => []]]);
                break;
            case 'getKnownFilePathsByTitlePath':
                $this->filesClient->expects(self::once())->method('getPaths')->with($this->context, 5)->willReturn(['episode.mkv']);
                break;
            case 'getFilesByTitlePath':
            case 'editFiles':
                $this->filesClient->expects(self::once())->method('getFiles')->with($this->context, 5)->willReturn([$file]);
                if ($method === 'editFiles') {
                    $this->fileEditorProcessor->expects(self::once())->method('updateFiles')->willReturn([['fileIds' => [1], 'fields' => [], 'success' => true]]);
                }
                break;
            case 'renameTitleDirectory':
                $this->folderRenameProcessor->expects(self::once())->method('renameTitleDirectory')->with($this->context, $record, null)
                    ->willReturn(Result::successWithObject(new \App\MediaManager\Models\MediaManagerFolderRename('Title', \App\MediaManager\Models\MediaManagerFolderRenameState::Requested)));
                break;
        }

        $processor = $this->build(resolver: $resolver);
        $actual = match ($method) {
            'addTag', 'removeTag' => $processor->{$method}($path, 'lock'),
            'editFiles' => $processor->editFiles($path, [['id' => 1, 'fields' => []]]),
            default => $processor->{$method}($path),
        };
        if ($actual instanceof Result) {
            self::assertTrue($actual->isSuccess());
            if ($method === 'resolveTitle') {
                $title = $actual->getValue();
                self::assertInstanceOf(\App\Connections\Servarr\Models\ServarrTitleRef::class, $title);
                self::assertSame(5, $title->itemId);
            }
            return;
        }
        self::assertSame(match ($method) {
            'rescan' => true,
            'getTags' => [['id' => 9, 'label' => 'lock', 'tag' => []]],
            'getFilesByTitlePath' => [$file],
            'editFiles' => [['fileIds' => [1], 'fields' => [], 'success' => true]],
            'getEpisodeFilesCustomFormatScores' => $scores,
            'getQualityProfile' => $profile,
            default => self::fail('Unsupported action fixture.'),
        }, $actual);
    }

    /** @return iterable<string, array{string}> */
    public static function changeSinkActions(): iterable
    {
        yield 'rescan after a file move' => ['rescan'];
        yield 'Add Release Group Tags reads tags' => ['getTags'];
        yield 'Add Release Group Tags adds a tag' => ['addTag'];
    }

    /**
     * The change sinks and Add Release Group Tags pass a file path, and the folder token sits on the
     * title folder above it, so the action reads the token there.
     */
    #[DataProvider('changeSinkActions')]
    public function testAFilePathFindsTheTokenOnItsTitleFolder(string $method): void
    {
        $titlePath = '/media/TV/Show {tvdb-81189}';
        $filePath = $titlePath . '/Season 01/Show - S01E01.mkv';
        $meta = ServarrTypeMeta::forType('sonarr');
        self::assertNotNull($meta);
        $this->context = new ServarrContext($meta, $filePath, 'http://service', 'key', 7, 'Main', scanRequests: \App\Connections\Registry\ScanRequests::All);
        $this->contextProcessor->method('create')->willReturn($this->context);
        $this->mediaRepository->method('findTitleByPath')->willReturn(Result::success());
        $lookup = $this->createMock(\App\Connections\Servarr\Clients\ServarrLookupClient::class);
        $lookup->expects(self::once())->method('findItemId')->with(self::anything(), '81189')->willReturn(Result::successWithInt(5));
        $http = self::createStub(\App\Core\Http\HttpClient::class);
        $http->method('get')->willReturn([
            'ok' => true, 'status' => 200, 'body' => json_encode(['id' => 5, 'path' => $titlePath], JSON_THROW_ON_ERROR), 'error' => null,
        ]);
        $logger = self::createStub(LoggerInterface::class);
        $resolver = new ServarrTitleResolver(
            $this->mediaRepository,
            new ServarrContextProcessor(
                self::createStub(\App\Connections\Registry\ConnectionRegistry::class),
                self::createStub(\App\Config\Registry\LibraryRegistry::class),
                self::noLibraryPathRows(),
                $logger,
            ),
            $lookup,
            new \App\Connections\Servarr\Clients\ServarrItemClient($logger, $http, new \App\Connections\Servarr\Clients\ServarrFetchFailureTracker()),
            self::titlePaths($titlePath),
            new ResultHandler($logger),
            new ServarrTitleHolder(new \App\Connections\Servarr\Clients\ServarrItemClient($logger, $http, new \App\Connections\Servarr\Clients\ServarrFetchFailureTracker()), new ServarrContextProcessor(
                self::createStub(\App\Connections\Registry\ConnectionRegistry::class),
                self::createStub(\App\Config\Registry\LibraryRegistry::class),
                self::noLibraryPathRows(),
                $logger,
            ), $this->mediaRepository, new ResultHandler($logger), new NoOwedPathSender()),
        );
        match ($method) {
            'rescan' => $this->commandProcessor->expects(self::once())->method('sendRescanCommand')->with($this->context, 5)->willReturn(true),
            'getTags' => $this->tagProcessor->expects(self::once())->method('getTags')->with($this->context, 5)->willReturn([]),
            default => $this->tagProcessor->expects(self::once())->method('addTag')->with($this->context, 5, 'lock')->willReturn(Result::successWithBool(true)),
        };

        $processor = $this->build(resolver: $resolver);
        $actual = match ($method) {
            'rescan' => $processor->rescan($filePath),
            'getTags' => $processor->getTags($filePath),
            default => $processor->addTag($filePath, 'lock')->isSuccess(),
        };

        self::assertSame($method === 'getTags' ? [] : true, $actual);
    }

    /** Answers `$titlePath` for every path inside it, and every other path as its own title. */
    private static function titlePaths(string $titlePath = ''): \App\Library\Paths\TitlePathResolver
    {
        $titlePaths = self::createStub(\App\Library\Paths\TitlePathResolver::class);
        $titlePaths->method('getTitlePath')->willReturnCallback(
            static fn(string $path): string => $titlePath !== '' && str_starts_with($path, $titlePath) ? $titlePath : $path,
        );
        return $titlePaths;
    }

    // resolveTitle

    public function testResolveTitleIsANoOpWhenNoConnectionCoversThePath(): void
    {
        $this->contextProcessor->method('create')->willReturn(null);
        $this->titleResolver->expects($this->never())->method('resolve');

        self::assertTrue($this->build()->resolveTitle(self::TITLE_PATH)->isNoOp());
    }

    public function testResolveTitleIsANoOpForLidarr(): void
    {
        $meta = ServarrTypeMeta::forType('lidarr');
        self::assertNotNull($meta);
        $this->contextProcessor->method('create')->willReturn(new ServarrContext($meta, '/music/Artist', 'http://host', 'k'));
        $this->titleResolver->expects($this->never())->method('resolve');

        self::assertTrue($this->build()->resolveTitle('/music/Artist')->isNoOp());
    }

    public function testResolveTitleWarnsWhenTheFolderNameHasNoId(): void
    {
        $this->contextProcessor->method('create')->willReturn($this->context);
        $this->titleResolver->method('resolve')->willReturn(Result::invalidArgumentFailure('Main has not matched this title yet.', LogLevel::Warning));

        $result = $this->build()->resolveTitle('/media/Movies/No Id Here');

        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertSame(LogLevel::Warning, $result->getLogLevel());
    }

    /**
     * The lookup's own message reaches the user, so a server that did not answer is not called empty.
     *
     * @param Result<int> $lookup
     */
    #[DataProvider('unresolvedLookups')]
    public function testResolveTitleWarnsWithTheLookupsReason(Result $lookup): void
    {
        $this->contextProcessor->method('create')->willReturn($this->context);
        $this->contextProcessor->method('extractExternalId')->willReturn('123');
        $this->titleResolver->method('resolve')->willReturn($lookup);

        $result = $this->build()->resolveTitle(self::TITLE_PATH);

        self::assertTrue($result->isCommandFailure());
        self::assertSame($lookup->getMessage(), $result->getMessage());
        self::assertSame($lookup->getFailureReason(), $result->getFailureReason());
        self::assertSame(LogLevel::Warning, $result->getLogLevel());
    }

    /**
     * A copy of a title the service holds at another folder sends nothing and fails nothing.
     * The resolver logged it at info, so a task over a second root folder skips each copy
     * rather than raising a warning or an error for it. Its files are tracked nowhere.
     */
    public function testACopyIsSkippedByEveryWriteThatAsksTheResolver(): void
    {
        $this->contextProcessor->method('create')->willReturn($this->context);
        $message = 'Radarr holds movie 55 at "/movies/Film", which is another folder than "/copy/Film". Nothing is sent to it from this title.';
        $this->titleResolver->method('resolve')->willReturn(
            Result::noOp($message)->withFailureReason(MediaManagerNoItemReason::HeldAtAnotherFolder),
        );
        $this->tagProcessor->expects($this->never())->method('addTag');
        $this->tagProcessor->expects($this->never())->method('removeTag');
        $this->folderRenameProcessor->expects($this->never())->method('renameTitleDirectory');
        $this->filesClient->expects($this->never())->method('getFiles');
        $processor = $this->build();

        $resolved = $processor->resolveTitle(self::TITLE_PATH);
        $added = $processor->addTag(self::TITLE_PATH, 'fresh');
        $removed = $processor->removeTag(self::TITLE_PATH, 'fresh');
        $renamed = $processor->renameTitleDirectory(self::TITLE_PATH);

        foreach ([$resolved, $renamed] as $answer) {
            self::assertTrue($answer->isNoOp());
            self::assertSame($message, $answer->getMessage());
            self::assertSame(LogLevel::Debug, $answer->getLogLevel());
        }
        foreach ([$added, $removed] as $answer) {
            self::assertTrue($answer->isSuccess());
            self::assertFalse($answer->getValue());
            self::assertSame($message, $answer->getMessage());
        }
        self::assertSame([], $processor->getFilesByTitlePath(self::TITLE_PATH), 'The service tracks none of the files of a copy.');
    }

    /** @return iterable<string, array{Result<int>}> */
    public static function unresolvedLookups(): iterable
    {
        yield 'held by no record' => [Result::noOp('Radarr holds no movie with tmdb id 123.', LogLevel::Warning)->withFailureReason(MediaManagerNoItemReason::NotMatched)];
        yield 'no answer' => [Result::runtimeFailure('Radarr did not answer the lookup of tmdb id 123. The task log has the error.', LogLevel::Warning)];
    }

    public function testResolveTitleReturnsTheConnectionAndItemId(): void
    {
        $this->withResolvedItem(55);
        $this->titleResolver->expects($this->once())->method('resolve')->with($this->context, self::TITLE_PATH)
            ->willReturn(Result::successWithArray(['id' => 55]));

        $result = $this->build()->resolveTitle(self::TITLE_PATH);

        self::assertTrue($result->isSuccess());
        self::assertSame($this->context, $result->getValue()->context);
        self::assertSame(55, $result->getValue()->itemId);
    }

    /**
     * A series type Sonarr gives is read, a series it does not hold is a no-op, and an answer that
     * is missing or says nothing is a failure, so no episode is named by a guess.
     *
     * @param Result<array<string, mixed>> $answer
     */
    #[DataProvider('seriesTypeAnswers')]
    public function testTheTypeOfASeriesIsReadOrItsAbsenceSaid(Result $answer, string $expected): void
    {
        $this->contextProcessor->method('create')->willReturn($this->context);
        $this->titleResolver->method('resolve')->willReturn($answer);

        $type = $this->build()->seriesType(self::TITLE_PATH);

        self::assertSame($expected, match (true) {
            $type->isNoOp()    => 'not held',
            $type->isSuccess() => $type->getValue()->value,
            default            => 'not known',
        });
    }

    /** @return iterable<string, array{Result<mixed>, string}> */
    public static function seriesTypeAnswers(): iterable
    {
        yield 'a daily series' => [Result::successWithArray(['id' => 55, 'seriesType' => 'daily']), 'daily'];
        yield 'an answer with no type' => [Result::successWithArray(['id' => 55]), 'not known'];
        yield 'a series it does not hold' => [Result::noOp('Sonarr holds no series there.'), 'not held'];
        yield 'a folder with no ID' => [Result::invalidArgumentFailure('Not matched yet.', LogLevel::Warning), 'not held'];
        yield 'no answer' => [Result::runtimeFailure('Sonarr did not answer.', LogLevel::Warning), 'not known'];
    }

    // delegation for the other facade methods

    public function testSyncTitleFolderNameDelegatesWithTheResolvedRecord(): void
    {
        $this->withResolvedItem(77);
        $this->folderRenameProcessor->expects($this->once())->method('renameTitleDirectory')
            ->with($this->context, ['id' => 77], null)
            ->willReturn(Result::successWithObject(new \App\MediaManager\Models\MediaManagerFolderRename('New', \App\MediaManager\Models\MediaManagerFolderRenameState::Requested)));

        self::assertTrue($this->build()->renameTitleDirectory(self::TITLE_PATH)->isSuccess());
    }

    /** The item is named by its id, because the title's path is the one the move changes. */
    public function testAMoveIsAwaitedByTheItemItMoves(): void
    {
        $this->withResolvedItem(77);
        $this->commandProcessor->expects(self::once())->method('awaitMove')->with($this->context, 42)->willReturn(Result::success());

        self::assertTrue($this->build()->awaitTitleFolderMove(self::TITLE_PATH, 42)->isSuccess());
    }

    public function testGetKnownFilePathsDelegatesToFilesClient(): void
    {
        $this->withResolvedItem(9);
        $this->filesClient->expects($this->atLeastOnce())->method('getPaths')->with($this->context, 9)->willReturn(['a.mkv', 'b.mkv']);

        $known = $this->build()->getKnownFilePathsByTitlePath(self::TITLE_PATH);
        self::assertTrue($known->isSuccess());
        self::assertSame(['a.mkv', 'b.mkv'], $known->getValue());
    }

    /**
     * A title the connection does not hold stays a no-op, apart from an unanswered lookup and
     * a folder with no id, so a caller never reads either as a title with no files.
     */
    #[DataProvider('unavailableKnownFilePaths')]
    public function testKnownFilePathsSayWhyThereAreNone(string $guard, string $status, string $message): void
    {
        $this->contextProcessor->method('create')->willReturn($guard === 'context' ? null : $this->context);
        $this->contextProcessor->method('extractExternalId')->willReturn($guard === 'external' ? null : '123');
        $this->titleResolver->method('resolve')->willReturn($guard === 'external'
            ? Result::invalidArgumentFailure('Main has not matched this title yet.')
            : ($guard === 'unheld'
            ? Result::noOp('Main holds no movie with tmdb id 123.')
            : Result::runtimeFailure('Main did not answer the lookup of tmdb id 123.')));
        $this->filesClient->expects(self::never())->method('getPaths');

        $known = $this->build()->getKnownFilePathsByTitlePath(self::TITLE_PATH);

        self::assertSame($status, $known->getStatus()->name);
        self::assertStringContainsString($message, $known->getMessage());
        if ($known->isSuccess()) {
            self::assertSame([], $known->getValue());
        }
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function unavailableKnownFilePaths(): iterable
    {
        yield 'no connection covers the folder' => ['context', 'Success', 'No media manager covers'];
        yield 'the folder names no id' => ['external', 'Failure', 'has not matched this title yet'];
        yield 'the connection holds no such title' => ['unheld', 'NoOp', 'holds no movie with tmdb id 123'];
        yield 'the lookup went unanswered' => ['unanswered', 'Failure', 'did not answer the lookup'];
    }

    public function testGetTagsReturnsEmptyWhenContextUnresolved(): void
    {
        $this->contextProcessor->method('create')->willReturn(null);
        $this->tagProcessor->expects($this->never())->method('getTags');

        self::assertSame([], $this->build()->getTags(self::TITLE_PATH));
    }

    public function testAddTagDelegatesToTagProcessor(): void
    {
        $this->withResolvedItem(12);
        $this->tagProcessor->expects($this->once())->method('addTag')
            ->with($this->context, 12, 'fresh')->willReturn(Result::successWithBool(true));

        $result = $this->build()->addTag(self::TITLE_PATH, 'fresh');
        self::assertTrue($result->isSuccess());
        self::assertTrue($result->getValue());
    }

    /** A file id absent from the resolved title never reaches its editor. */
    public function testFileEditsRefuseAnIdFromAnotherInstance(): void
    {
        $this->withResolvedItem();
        $this->filesClient->method('getFiles')->willReturn([ServarrApiFile::fromApiData(['id' => 211], 'movieId')]);
        $this->fileEditorProcessor->expects(self::never())->method('updateFiles');
        self::assertNull($this->build()->editFiles(self::TITLE_PATH, [['id' => 111, 'fields' => ['monitored' => false]]]));
    }

    // editFiles

    public function testEditFilesReturnsEmptyArrayForNoChangesWithoutCallingEditor(): void
    {
        $this->withResolvedItem();
        $this->fileEditorProcessor->expects($this->never())->method('updateFiles');

        self::assertSame([], $this->build()->editFiles(self::TITLE_PATH, []));
    }

    public function testEditFilesInvalidatesFilesCacheOnceAFileSucceeds(): void
    {
        $this->filesClient->method('getFiles')->willReturn([ServarrApiFile::fromApiData(['id' => 1], 'movieId')]);
        $this->withResolvedItem(30);
        $changes = [['id' => 1, 'fields' => ['a' => 'b']]];
        $results = [
            ['fileIds' => [1], 'fields' => [], 'success' => false],
            ['fileIds' => [2], 'fields' => [], 'success' => true],
        ];
        $this->fileEditorProcessor->method('updateFiles')->willReturn($results);
        $this->filesClient->expects($this->once())->method('invalidate')->with($this->context, 30);

        self::assertSame($results, $this->build()->editFiles(self::TITLE_PATH, $changes));
    }

    // syncTitleFolderPath

    /** @param list<array{remote: string, local: string}> $mappings */
    #[DataProvider('folderPathMappings')]
    public function testFolderSyncUsesOneRemoteCandidate(string $type, array $mappings, ?string $remotePath): void
    {
        $meta = ServarrTypeMeta::forType($type);
        self::assertNotNull($meta);
        $context = new ServarrContext($meta, '/local/Old', 'http://host', 'k', 7, pathMappings: $mappings, scanRequests: \App\Connections\Registry\ScanRequests::All);
        $this->contextProcessor->method('create')->willReturn($context);
        $this->mediaRepository->method('findTitleByPath')->willReturn(Result::successWithArray([
            'id' => 10, 'servarr_title_id' => 55, 'connection_id' => 7,
        ]));
        $this->mediaRepository->expects(self::once())->method('updateTitlePathById')
            ->with(10, '/local/New', self::anything())->willReturn(Result::successWithInt(1));
        $logger = $this->createMock(LoggerInterface::class);
        if ($remotePath === null) {
            $this->folderRenameProcessor->expects(self::never())->method('updateItemPath');
            $logger->expects(self::once())->method('warning')->with(self::callback(
                static fn(string $message): bool => str_contains($message, '/local/New')
                    && str_contains($message, '/remote/New') && str_contains($message, '/other/New'),
            ), 'ServarrProcessor');
        } else {
            $this->folderRenameProcessor->expects(self::once())->method('updateItemPath')
                ->with($context, 55, $remotePath, false)->willReturn(true);
            $logger->expects(self::never())->method('warning');
        }

        self::assertSame($remotePath !== null, $this->build($logger)->syncTitleFolderPath('/local/Old', '/local/New', rescan: false));
    }

    /** @return iterable<string, array{string, list<array{remote: string, local: string}>, ?string}> */
    public static function folderPathMappings(): iterable
    {
        foreach (['sonarr', 'radarr'] as $type) {
            yield $type . ' mapped' => [$type, [['remote' => '/remote', 'local' => '/local']], '/remote/New'];
            yield $type . ' duplicate' => [$type, [
                ['remote' => '/remote/', 'local' => '/local'],
                ['remote' => '/remote', 'local' => '/local'],
            ], '/remote/New'];
            yield $type . ' ambiguous' => [$type, [
                ['remote' => '/remote', 'local' => '/local'],
                ['remote' => '/other', 'local' => '/local'],
            ], null];
        }
    }

    #[DataProvider('failedFolderRescans')]
    public function testFolderSyncFailsWhenRequestedRescanFails(string $failure): void
    {
        $this->contextProcessor->method('create')->willReturn($this->context);
        $this->contextProcessor->method('extractExternalId')->willReturn($failure === 'external' ? null : '123');
        $this->titleResolver->method('resolve')->willReturn($failure === 'command' ? Result::successWithArray(['id' => 55]) : Result::dependencyFailure('Unresolved'));
        $this->commandProcessor->method('sendRescanCommand')->willReturn(false);
        $this->mediaRepository->method('findTitleByPath')->willReturn(Result::successWithArray([
            'id' => 10, 'servarr_title_id' => 55, 'connection_id' => 7,
        ]));
        $this->mediaRepository->method('updateTitlePathById')->willReturn(Result::successWithInt(1));
        $this->folderRenameProcessor->method('updateItemPath')->willReturn(true);

        self::assertFalse($this->build()->syncTitleFolderPath('/old', '/new'));
    }

    /** @return iterable<string, array{string}> */
    public static function failedFolderRescans(): iterable
    {
        yield 'external' => ['external'];
        yield 'lookup' => ['lookup'];
        yield 'command' => ['command'];
    }

    /**
     * With reads, a Sonarr or Radarr rescan of a file a title holds is waited for, and the title
     * is held to be read again only once the rescan ended.
     *
     * @param Result<mixed> $waited
     * @param array<string, list<string>> $held
     */
    #[DataProvider('waitedRescans')]
    public function testARescanWithReadsWaitsAndHoldsTheTitleOfTheFile(Result $waited, array $held): void
    {
        $this->withResolvedItem(55);
        $this->mediaRepository->expects(self::once())->method('findTitlePathOf')->with(self::TITLE_PATH . '/Movie.mkv')->willReturn(Result::successWithString(self::TITLE_PATH));
        $this->commandProcessor->expects(self::never())->method('sendRescanCommand');
        $this->commandProcessor->expects(self::once())->method('rescanAndWait')->with($this->context, 55)->willReturn($waited);
        $reads = new \App\Connections\Servarr\Updates\ServarrRescanReads();

        self::assertSame($held !== [], $this->build()->rescan(self::TITLE_PATH . '/Movie.mkv', $reads));
        self::assertSame($held, $reads->byType());
    }

    /** @return iterable<string, array{Result<mixed>, array<string, list<string>>}> */
    public static function waitedRescans(): iterable
    {
        yield 'ended' => [Result::success(), ['radarr' => [self::TITLE_PATH]]];
        yield 'no answer' => [Result::runtimeFailure('still running'), []];
    }

    /** A path no title holds is rescanned as before, with nothing to read again. */
    public function testARescanWithReadsOfAPathNoTitleHoldsIsSentWithoutAWait(): void
    {
        $this->withResolvedItem(55);
        $this->mediaRepository->method('findTitlePathOf')->willReturn(Result::success());
        $this->commandProcessor->expects(self::never())->method('rescanAndWait');
        $this->commandProcessor->expects(self::once())->method('sendRescanCommand')->willReturn(true);
        $reads = new \App\Connections\Servarr\Updates\ServarrRescanReads();

        self::assertTrue($this->build()->rescan('/elsewhere/Extras', $reads));
        self::assertSame([], $reads->byType());
    }

    #[DataProvider('lidarrRescanOutcomes')]
    public function testRescanReturnsLidarrOutcome(bool $sent): void
    {
        $meta = ServarrTypeMeta::forType('lidarr');
        self::assertNotNull($meta);
        $context = new ServarrContext($meta, '/music/Artist', 'http://host', 'k', scanRequests: \App\Connections\Registry\ScanRequests::All);
        $this->contextProcessor->method('create')->willReturn($context);
        $this->lidarrUpdateProcessor->expects(self::once())->method('rescanPath')
            ->with($context, '/music/Artist')->willReturn($sent);

        self::assertSame($sent, $this->build()->rescan('/music/Artist'));
    }

    /** @return iterable<string, array{bool}> */
    public static function lidarrRescanOutcomes(): iterable
    {
        yield 'sent' => [true];
        yield 'refused' => [false];
    }

    public function testSyncTitleFolderPathReturnsFalseWhenTitleLookupFails(): void
    {
        $this->mediaRepository->method('findTitleByPath')->willReturn(Result::commandFailure('db down'));
        $this->folderRenameProcessor->expects($this->never())->method('updateItemPath');

        self::assertFalse($this->build()->syncTitleFolderPath('/old', '/new'));
    }

    public function testSyncTitleFolderPathReturnsFalseWhenTitleNeverSynced(): void
    {
        // servarr_title_id 0 → title exists but was never synced → no push. The rest
        // of the happy path is fully wired, so the never-synced guard is the ONLY
        // thing that can make this return false (isolating the `< 1` boundary).
        $this->mediaRepository->method('findTitleByPath')->willReturn(
            Result::successWithArray(['id' => 10, 'servarr_title_id' => 0, 'connection_id' => null]),
        );
        $this->contextProcessor->method('create')->willReturn($this->context);
        $this->mediaRepository->method('updateTitlePathById')->willReturn(Result::successWithInt(1));
        // Guard must short-circuit before any path push; if the boundary breaks, the
        // mutated code reaches this call and the never-expectation fails.
        $this->folderRenameProcessor->expects($this->never())->method('updateItemPath');

        self::assertFalse($this->build()->syncTitleFolderPath('/old', '/new'));
    }

    public function testSyncTitleFolderPathReturnsFalseWhenPathUpdateFails(): void
    {
        $this->mediaRepository->method('findTitleByPath')->willReturn(
            Result::successWithArray(['id' => 10, 'servarr_title_id' => 5, 'connection_id' => 7]),
        );
        $this->contextProcessor->method('create')->willReturn($this->context);
        $this->folderRenameProcessor->method('updateItemPath')->willReturn(false);
        $this->mediaRepository->expects($this->once())->method('updateTitlePathById')
            ->with(10, '/new', $this->isString())
            ->willReturn(Result::successWithInt(1));

        self::assertFalse($this->build()->syncTitleFolderPath('/old', '/new'));
        self::assertSame([['mediaTitleId' => 10, 'itemId' => 5, 'from' => '/old', 'to' => '/new', 'reason' => 'It did not accept the path update.']], $this->owedPaths->owed);
    }

    /**
     * A move the service does not answer for keeps the folder here and owes the service the new
     * folder, so the original is not refused later as a copy of the folder it left.
     */
    public function testAMoveTheServiceDoesNotAnswerForIsOwed(): void
    {
        $this->mediaRepository->method('findTitleByPath')->willReturn(
            Result::successWithArray(['id' => 10, 'servarr_title_id' => 5, 'connection_id' => 7]),
        );
        $this->contextProcessor->method('create')->willReturn($this->context);
        $this->mediaRepository->expects($this->once())->method('updateTitlePathById')->with(10, '/new', $this->isString())->willReturn(Result::successWithInt(1));
        $holder = self::createStub(ServarrTitleHolder::class);
        $holder->method('readHeldItem')->willReturn(Result::dependencyFailure('Main did not answer movie 5: Connection refused'));
        $this->folderRenameProcessor->expects($this->never())->method('updateItemPath');

        self::assertFalse($this->build(holder: $holder)->syncTitleFolderPath('/old', '/new'));
        self::assertSame([['mediaTitleId' => 10, 'itemId' => 5, 'from' => '/old', 'to' => '/new', 'reason' => 'Main did not answer movie 5: Connection refused']], $this->owedPaths->owed);
    }

    /** A copy the service holds elsewhere moves only here and owes nothing. */
    public function testACopyThatMovesOwesNothing(): void
    {
        $this->mediaRepository->method('findTitleByPath')->willReturn(
            Result::successWithArray(['id' => 10, 'servarr_title_id' => 5, 'connection_id' => 7]),
        );
        $this->contextProcessor->method('create')->willReturn($this->context);
        $this->mediaRepository->method('updateTitlePathById')->willReturn(Result::successWithInt(1));
        $holder = self::createStub(ServarrTitleHolder::class);
        $holder->method('readHeldItem')->willReturn(Result::noOp('Radarr holds movie 5 at "/media/Other", which is another folder than "/old".'));
        $this->folderRenameProcessor->expects($this->never())->method('updateItemPath');

        self::assertTrue($this->build(holder: $holder)->syncTitleFolderPath('/old', '/new'));
        self::assertSame([], $this->owedPaths->owed);
    }

    public function testSyncTitleFolderPathAlwaysUpdatesLocalPathWhenExternalSyncIsDisabled(): void
    {
        $this->mediaRepository->method('findTitleByPath')->willReturn(
            Result::successWithArray(['id' => 10, 'servarr_title_id' => 5, 'connection_id' => 7]),
        );
        $this->mediaRepository->expects($this->once())->method('updateTitlePathById')
            ->with(10, '/new', $this->isString())
            ->willReturn(Result::successWithInt(1));
        $this->contextProcessor->method('create')->willReturn(null);
        $this->folderRenameProcessor->expects($this->never())->method('updateItemPath');
        $this->commandProcessor->expects($this->never())->method('sendRescanCommand');

        self::assertTrue($this->build()->syncTitleFolderPath('/old', '/new', updateServarr: false));
    }

    public function testSyncTitleFolderPathSkipsTheArrWhenFileChangeUpdatesAreOff(): void
    {
        $meta = ServarrTypeMeta::forType('radarr');
        self::assertNotNull($meta);
        $silent = new ServarrContext($meta, self::TITLE_PATH, 'http://host', 'k', 7);
        $this->mediaRepository->method('findTitleByPath')->willReturn(
            Result::successWithArray(['id' => 10, 'servarr_title_id' => 5, 'connection_id' => 7]),
        );
        $this->mediaRepository->expects($this->once())->method('updateTitlePathById')
            ->with(10, '/new', $this->isString())
            ->willReturn(Result::successWithInt(1));
        $this->contextProcessor->method('create')->willReturn($silent);
        $this->folderRenameProcessor->expects($this->never())->method('updateItemPath');
        $this->commandProcessor->expects($this->never())->method('sendRescanCommand');

        self::assertTrue($this->build()->syncTitleFolderPath('/old', '/new'));
    }

    /**
     * The Lidarr branch leaves the whole decision to `syncFolderPath()`, so the flag has to
     * arrive in its fourth argument. Read the other way, the branch returns before any of
     * the guards the Sonarr and Radarr path uses, and a Lidarr connection opted out of file
     * change updates would be called anyway.
     */
    public function testSyncTitleFolderPathTellsLidarrTheConnectionHasFileChangeUpdatesOff(): void
    {
        $meta = ServarrTypeMeta::forType('lidarr');
        self::assertNotNull($meta);
        $silent = new ServarrContext($meta, '/music/Artist/Album', 'http://lidarr', 'k', 7);
        $this->contextProcessor->method('create')->willReturn($silent);
        $this->lidarrUpdateProcessor->expects(self::once())
            ->method('syncFolderPath')
            ->with($silent, '/old', '/new', false)
            ->willReturn(true);

        self::assertTrue($this->build()->syncTitleFolderPath('/old', '/new'));
    }

    #[DataProvider('appChoices')]
    public function testSyncTitleFolderPathTellsLidarrTheConnectionHasFileChangeUpdatesOn(\App\Connections\Registry\ScanRequests $choice): void
    {
        $meta = ServarrTypeMeta::forType('lidarr');
        self::assertNotNull($meta);
        $opted = new ServarrContext($meta, '/music/Artist/Album', 'http://lidarr', 'k', 7, scanRequests: $choice);
        $this->contextProcessor->method('create')->willReturn($opted);
        $this->lidarrUpdateProcessor->expects(self::once())
            ->method('syncFolderPath')
            ->with($opted, '/old', '/new', true)
            ->willReturn(true);

        self::assertTrue($this->build()->syncTitleFolderPath('/old', '/new'));
    }

    public function testSyncTitleFolderPathRetriesExternalUpdateWhenLocalPathAlreadyMoved(): void
    {
        $this->mediaRepository->expects($this->exactly(2))
            ->method('findTitleByPath')
            ->willReturnOnConsecutiveCalls(
                Result::success('old title path absent.')->withCategory('test'),
                Result::successWithArray(['id' => 10, 'servarr_title_id' => 5, 'connection_id' => 7]),
            );
        $this->mediaRepository->expects($this->never())->method('updateTitlePathById');
        $this->contextProcessor->method('create')->willReturn($this->context);
        $this->folderRenameProcessor->expects($this->once())->method('updateItemPath')
            ->with($this->context, 5, '/new', false)
            ->willReturn(true);

        self::assertTrue($this->build()->syncTitleFolderPath('/old', '/new', rescan: false));
    }

    public function testSyncTitleFolderPathPersistsThenPushesAndSkipsRescanWhenNotRequested(): void
    {
        $this->mediaRepository->method('findTitleByPath')->willReturn(
            Result::successWithArray(['id' => 10, 'servarr_title_id' => 5, 'connection_id' => 7]),
        );
        $this->contextProcessor->method('create')->willReturn($this->context);
        $this->folderRenameProcessor->expects($this->once())->method('updateItemPath')
            ->with($this->context, 5, '/new', false)
            ->willReturn(true);
        $this->mediaRepository->expects($this->once())->method('updateTitlePathById')
            ->with(10, '/new', $this->isString())
            ->willReturn(Result::successWithInt(1));
        // rescan=false → no rescan command issued.
        $this->commandProcessor->expects($this->never())->method('sendRescanCommand');

        self::assertTrue($this->build()->syncTitleFolderPath('/old', '/new', rescan: false));
    }

    public function testSyncTitleFolderPathScopesTheSatelliteIdToTheResolvedConnection(): void
    {
        $capturedConnectionId = null;
        $this->mediaRepository->expects(self::once())
            ->method('findTitleByPath')
            ->willReturnCallback(
                static function (string $path, ?int $connectionId) use (&$capturedConnectionId): Result {
                    $capturedConnectionId = $connectionId;
                    return Result::successWithArray([
                        'id' => 10,
                        'servarr_title_id' => 5,
                        'connection_id' => $connectionId,
                    ]);
                },
            );
        $this->contextProcessor->method('create')->willReturn($this->context);
        $this->mediaRepository->method('updateTitlePathById')->willReturn(Result::successWithInt(1));
        $this->folderRenameProcessor->method('updateItemPath')->willReturn(true);

        self::assertTrue($this->build()->syncTitleFolderPath('/old', '/new', rescan: false));
        self::assertSame(7, $capturedConnectionId);
    }

    public function testSyncTitleFolderPathNeverSendsOneConnectionsIdToAnother(): void
    {
        $otherMeta = ServarrTypeMeta::forType('radarr');
        self::assertNotNull($otherMeta);
        $otherConnection = new ServarrContext($otherMeta, '/new', 'http://other', 'k', 8);
        $this->contextProcessor->method('create')->willReturnOnConsecutiveCalls(
            $this->context,
            $otherConnection,
        );
        $this->mediaRepository->method('findTitleByPath')->willReturn(Result::successWithArray([
            'id' => 10,
            'servarr_title_id' => 5,
            'connection_id' => 7,
        ]));
        $this->mediaRepository->method('updateTitlePathById')->willReturn(Result::successWithInt(1));
        $this->folderRenameProcessor->expects(self::never())->method('updateItemPath');

        self::assertFalse($this->build()->syncTitleFolderPath('/old', '/new', rescan: false));
    }

    #[DataProvider('appChoices')]
    public function testFolderPathSyncWritesForAppAndAll(\App\Connections\Registry\ScanRequests $choice): void
    {
        $context = new ServarrContext($this->context->getMeta(), self::TITLE_PATH, 'http://host', 'key', 7, scanRequests: $choice);
        $this->contextProcessor->method('create')->willReturn($context);
        $this->mediaRepository->method('findTitleByPath')->willReturn(Result::successWithArray(['id' => 10, 'servarr_title_id' => 5, 'connection_id' => 7]));
        $this->mediaRepository->method('updateTitlePathById')->willReturn(Result::successWithInt(1));
        $this->folderRenameProcessor->expects(self::once())->method('updateItemPath')->with($context, 5, '/new')->willReturn(true);
        self::assertTrue($this->build()->syncTitleFolderPath('/old', '/new', rescan: false));
    }

    public function testExplicitTitleRescanBypassesAnOffConnection(): void
    {
        $context = new ServarrContext($this->context->getMeta(), self::TITLE_PATH, 'http://host', 'key', 7);
        $commands = $this->createMock(ServarrCommandProcessor::class);
        $commands->expects(self::once())->method('rescanAndWait')->with($context, 55)->willReturn(Result::success());
        $rescans = \Tests\Support\MediaManager\MediaManagerPorts::servarrCommands(
            $this->build(),
            $commands,
            self::createStub(\App\Connections\Servarr\Updates\ServarrFileRenameProcessor::class),
        );
        self::assertTrue($rescans->rescanAndWait(new \App\Connections\Servarr\Models\ServarrTitleRef($context, 55), mayAddTitles: true)->isSuccess());
    }

    // rescan

    /** @return iterable<string, array{\App\Connections\Registry\ScanRequests}> */
    public static function appChoices(): iterable
    {
        yield 'app' => [\App\Connections\Registry\ScanRequests::App];
        yield 'all' => [\App\Connections\Registry\ScanRequests::All];
    }

    #[DataProvider('appChoices')]
    public function testRescanSendsTypeSpecificRescanCommandForResolvedItem(\App\Connections\Registry\ScanRequests $choice): void
    {
        $this->context = new ServarrContext($this->context->getMeta(), self::TITLE_PATH, 'http://host', 'k', 7, scanRequests: $choice);
        $this->withResolvedItem(88);
        // radarr rescan command name, resolved item ID.
        $this->commandProcessor->expects($this->once())->method('sendRescanCommand')
            ->with($this->context, 88, 'RescanMovie')
            ->willReturn(true);

        self::assertTrue($this->build()->rescan(self::TITLE_PATH));
    }

    public function testLidarrRescanUsesFolderScopedUpdateProcessorWithoutFolderNameIdLookup(): void
    {
        $meta = ServarrTypeMeta::forType('lidarr');
        self::assertNotNull($meta);
        $lidarr = new ServarrContext(
            $meta,
            '/music/Artist/Album',
            'http://lidarr',
            'k',
            scanRequests: \App\Connections\Registry\ScanRequests::All,
        );
        $this->contextProcessor->method('create')->willReturn($lidarr);
        $this->titleResolver->expects(self::never())->method('resolve');
        $this->lidarrUpdateProcessor->expects(self::once())
            ->method('rescanPath')
            ->with($lidarr, '/music/Artist/Album/track.flac')
            ->willReturn(true);

        self::assertTrue($this->build()->rescan('/music/Artist/Album/track.flac'));
    }

    public function testRescanDoesNothingWhenTheConnectionHasFileChangeUpdatesOff(): void
    {
        $meta = ServarrTypeMeta::forType('radarr');
        self::assertNotNull($meta);
        $silent = new ServarrContext($meta, self::TITLE_PATH, 'http://host', 'k', 7);
        $this->contextProcessor->method('create')->willReturn($silent);
        $this->titleResolver->expects(self::never())->method('resolve');
        $this->commandProcessor->expects(self::never())->method('sendRescanCommand');

        self::assertTrue($this->build()->rescan(self::TITLE_PATH));
    }

    /**
     * Guards preserve each operation's unavailable result.
     * @param non-empty-string $operation
     */
    #[DataProvider('unavailableOperations')]
    public function testUnavailableOperationStopsBeforeDelegation(string $operation, string $guard, mixed $expected): void
    {
        $this->contextProcessor->method('create')->willReturn($guard === 'context' ? null : $this->context);
        $this->contextProcessor->method('extractExternalId')->willReturn($guard === 'external' ? null : '123');
        $this->titleResolver->method('resolve')->willReturn($guard === 'external' ? Result::invalidArgumentFailure('Main has not matched this title yet.') : Result::dependencyFailure('Unresolved'));
        $delegate = match ($operation) {
            'getTags' => $this->tagProcessor,
            'getFilesByTitlePath' => $this->filesClient,
            'editFiles' => $this->fileEditorProcessor,
            'renameTitleDirectory' => $this->folderRenameProcessor,
            default => null,
        };
        $method = match ($operation) {
            'getFilesByTitlePath' => 'getFiles',
            'editFiles' => 'updateFiles',
            default => $operation,
        };
        $delegate?->expects(self::never())->method($method);

        $processor = $this->build();
        $actual = $operation === 'editFiles'
            ? $processor->editFiles(self::TITLE_PATH, [['id' => 1, 'fields' => ['monitored' => false]]])
            : $processor->{$operation}(self::TITLE_PATH);

        if ($operation === 'renameTitleDirectory') {
            self::assertInstanceOf(Result::class, $actual);
            self::assertTrue($actual->isFailure());
            return;
        }
        self::assertSame($expected, $actual);
    }

    /**
     * The tags of a title no connection covers or Tabularr has no id for are none, and of a title
     * whose lookup went unanswered null, so Add Release Group Tags does not read a silent manager
     * as a title with no tags.
     *
     * @return iterable<string, array{string, string, mixed}>
     */
    public static function unavailableOperations(): iterable
    {
        foreach (['context', 'external', 'lookup'] as $guard) {
            foreach ([
                'getTags' => $guard === 'lookup' ? null : [],
                'getFilesByTitlePath' => null,
                'editFiles' => null,
                'renameTitleDirectory' => false,
                'getEpisodeFilesCustomFormatScores' => null,
                'getQualityProfile' => null,
            ] as $operation => $expected) {
                yield $operation . '/' . $guard => [$operation, $guard, $expected];
            }
        }
    }

    /**
     * Tag writes require both identifiers and a supported context.
     * @param 'addTag'|'removeTag' $operation
     */
    #[DataProvider('unavailableTagWrites')]
    public function testUnavailableTagWriteDoesNotSendAChange(string $operation, string $guard): void
    {
        $this->contextProcessor->method('create')->willReturn($guard === 'context' ? null : $this->context);
        $this->contextProcessor->method('extractExternalId')->willReturn($guard === 'external' ? null : '123');
        $this->titleResolver->method('resolve')->willReturn($guard === 'external' ? Result::invalidArgumentFailure('Main has not matched this title yet.') : Result::dependencyFailure('Unresolved'));
        $this->tagProcessor->expects(self::never())->method($operation);

        $result = $this->build()->{$operation}(self::TITLE_PATH, 'fresh');
        if ($guard === 'lookup') {
            self::assertTrue($result->isFailure());
            self::assertSame('Unresolved', $result->getMessage());
            return;
        }
        self::assertTrue($result->isSuccess());
        self::assertFalse($result->getValue());
        self::assertSame($guard === 'context' ? 'No media manager covers this title' : 'Main has not matched this title yet.', \App\Tasks\Batch\Results\FileReport::failure($result)->summary);
    }

    /** @return iterable<string, array{string, string}> */
    public static function unavailableTagWrites(): iterable
    {
        foreach (['addTag', 'removeTag'] as $operation) {
            foreach (['context', 'external', 'lookup'] as $guard) {
                yield $operation . '/' . $guard => [$operation, $guard];
            }
        }
    }

    public function testRemoveTagForwardsTheResolvedIdentityAndLabel(): void
    {
        $this->withResolvedItem();
        $this->tagProcessor->expects(self::once())->method('removeTag')->with($this->context, 55, 'fresh')->willReturn(Result::successWithBool(true));

        $result = $this->build()->removeTag(self::TITLE_PATH, 'fresh');
        self::assertTrue($result->isSuccess());
        self::assertTrue($result->getValue());
    }

    public function testReadOperationsPreserveTheirDelegatedValues(): void
    {
        $this->withResolvedItem();
        $tags = [['id' => 2, 'label' => 'fresh', 'tag' => ['id' => 2, 'label' => 'fresh']]];
        $files = [6 => ServarrApiFile::fromApiData(['id' => 6, 'movieId' => 55], 'movieId')];
        $scores = ['movie.mkv' => ['totalScore' => 10, 'breakdown' => []]];
        $profile = ServarrQualityProfile::fromApiData(['id' => 3, 'name' => 'HD']);
        $this->tagProcessor->method('getTags')->willReturn($tags);
        $this->filesClient->method('getFiles')->willReturn($files);
        $this->customFormatProcessor->method('getItemFilesCustomFormatScores')->willReturn($scores);
        $this->customFormatProcessor->method('getItemQualityProfile')->willReturn($profile);
        $processor = $this->build();

        self::assertSame($tags, $processor->getTags(self::TITLE_PATH));
        self::assertSame($files, $processor->getFilesByTitlePath(self::TITLE_PATH));
        self::assertSame($scores, $processor->getEpisodeFilesCustomFormatScores(self::TITLE_PATH));
        self::assertSame($profile, $processor->getQualityProfile(self::TITLE_PATH));
    }

    public function testFailedFileEditsPreserveResultsAndLeaveTheCacheIntact(): void
    {
        $this->filesClient->method('getFiles')->willReturn([ServarrApiFile::fromApiData(['id' => 1], 'movieId')]);
        $this->withResolvedItem();
        $changes = [['id' => 1, 'fields' => ['monitored' => false]]];
        $results = [['fileIds' => [1], 'fields' => ['monitored' => false], 'success' => false]];
        $this->fileEditorProcessor->expects(self::once())->method('updateFiles')->with($this->context, $changes)->willReturn($results);
        $this->filesClient->expects(self::never())->method('invalidate');

        self::assertSame($results, $this->build()->editFiles(self::TITLE_PATH, $changes));
    }

    public function testPartialFileEditsInvalidateOnlyOnceAndPreserveEveryResult(): void
    {
        $this->filesClient->method('getFiles')->willReturn([ServarrApiFile::fromApiData(['id' => 1], 'movieId')]);
        $this->withResolvedItem();
        $changes = [['id' => 1, 'fields' => ['monitored' => false]]];
        $results = [
            ['fileIds' => [1], 'fields' => [], 'success' => false],
            ['fileIds' => [2], 'fields' => [], 'success' => true],
            ['fileIds' => [3], 'fields' => [], 'success' => true],
        ];
        $this->fileEditorProcessor->method('updateFiles')->willReturn($results);
        $this->filesClient->expects(self::once())->method('invalidate')->with($this->context, 55);

        self::assertSame($results, $this->build()->editFiles(self::TITLE_PATH, $changes));
    }

    /** A title the library does not know, or could not look up, has no id to send. */
    #[DataProvider('localSyncFailures')]
    public function testLocalSyncFailurePreventsExternalWrites(string $failure): void
    {
        $this->contextProcessor->method('create')->willReturn($this->context);
        $this->mediaRepository->method('findTitleByPath')->willReturnOnConsecutiveCalls(
            Result::success('No title.'),
            $failure === 'fallback' ? Result::databaseFailure('Read failed.') : Result::success('No title.'),
        );
        $this->folderRenameProcessor->expects(self::never())->method('updateItemPath');
        $this->commandProcessor->expects(self::never())->method('sendRescanCommand');

        self::assertFalse($this->build()->syncTitleFolderPath('/old', '/new'));
    }

    /** @return iterable<string, array{string}> */
    public static function localSyncFailures(): iterable
    {
        yield 'fallback read' => ['fallback'];
        yield 'absent at both paths' => ['missing'];
    }

    /** The title's files are in the new folder, so Sonarr is told of it although another title holds it here. */
    public function testATitleThatCannotTakeItsNewFolderHereIsStillMovedInTheMediaManager(): void
    {
        $this->contextProcessor->method('create')->willReturn($this->context);
        $this->mediaRepository->method('findTitleByPath')->willReturn(Result::successWithArray(['id' => 10, 'servarr_title_id' => 5, 'connection_id' => 7]));
        $this->mediaRepository->method('updateTitlePathById')->willReturn(Result::databaseFailure('UNIQUE constraint failed: media_titles.title_path'));
        $this->folderRenameProcessor->expects(self::once())->method('updateItemPath')->willReturn(true);
        $this->commandProcessor->expects(self::once())->method('sendRescanCommand')->with(self::anything(), 5, self::anything())->willReturn(true);
        $this->keptTitles = $this->createMock(TitlesKeptFromTheirFolder::class);
        $this->keptTitles->expects(self::once())->method('note')->with(self::TITLE_PATH, self::TITLE_PATH . ' X', self::stringContains('UNIQUE'));

        self::assertTrue($this->build()->syncTitleFolderPath(self::TITLE_PATH, self::TITLE_PATH . ' X'));
    }

    /** A connection identity and a destination context are required for a remote move. */
    #[DataProvider('externalSyncGuards')]
    public function testExternalSyncGuardPreservesTheLocalMove(string $guard): void
    {
        $context = $this->context;
        if ($guard === 'zero connection') {
            $context = new ServarrContext($context->getMeta(), self::TITLE_PATH, 'http://host', 'k', 0, scanRequests: \App\Connections\Registry\ScanRequests::All);
        }
        $this->contextProcessor->method('create')->willReturnOnConsecutiveCalls(
            $guard === 'missing connection' ? null : $context,
            null,
            null,
        );
        $this->mediaRepository->method('findTitleByPath')->willReturn(Result::successWithArray([
            'id' => 10, 'servarr_title_id' => 5, 'connection_id' => 7,
        ]));
        $this->mediaRepository->expects(self::once())->method('updateTitlePathById')
            ->with(10, '/new', self::isString())->willReturn(Result::successWithInt(1));
        $this->folderRenameProcessor->expects(self::never())->method('updateItemPath');

        self::assertFalse($this->build()->syncTitleFolderPath('/old', '/new'));
    }

    /** @return iterable<string, array{string}> */
    public static function externalSyncGuards(): iterable
    {
        yield 'missing connection' => ['missing connection'];
        yield 'zero connection' => ['zero connection'];
        yield 'missing destination' => ['missing destination'];
    }

    /**
     * A copy of a series in another root folder keeps the series id. Moving the copy moves only
     * the path here, so the series Sonarr holds at the other folder keeps its path and no
     * rescan reaches it.
     */
    public function testFolderSyncOfATitleTheServiceHoldsElsewhereMovesOnlyThePathHere(): void
    {
        $this->withResolvedItem(55);
        $this->mediaRepository->method('findTitleByPath')->willReturn(Result::successWithArray([
            'id' => 10, 'servarr_title_id' => 55, 'connection_id' => 7,
        ]));
        $this->mediaRepository->expects(self::once())->method('updateTitlePathById')
            ->with(10, '/new', self::anything())->willReturn(Result::successWithInt(1));
        $this->folderRenameProcessor->expects(self::never())->method('updateItemPath');
        $this->commandProcessor->expects(self::never())->method('sendRescanCommand');
        $holder = $this->createMock(ServarrTitleHolder::class);
        $holder->expects(self::once())->method('readHeldItem')->with($this->context, 55, ['/old', '/new'])
            ->willReturn(Result::noOp('Radarr holds movie 55 at "/movies-4k/Film", which is another folder than "/old".'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(
            'Radarr holds movie 55 at "/movies-4k/Film", which is another folder than "/old". Only the path here moved, to /new.',
            'ServarrProcessor',
        );

        self::assertTrue($this->build($logger, holder: $holder)->syncTitleFolderPath('/old', '/new'));
    }

    /** A read that cannot say where the service holds the item sends no path. */
    public function testFolderSyncSendsNoPathWhenTheHolderCannotBeRead(): void
    {
        $this->withResolvedItem(55);
        $this->mediaRepository->method('findTitleByPath')->willReturn(Result::successWithArray([
            'id' => 10, 'servarr_title_id' => 55, 'connection_id' => 7,
        ]));
        $this->mediaRepository->method('updateTitlePathById')->willReturn(Result::successWithInt(1));
        $this->folderRenameProcessor->expects(self::never())->method('updateItemPath');
        $this->commandProcessor->expects(self::never())->method('sendRescanCommand');
        $holder = self::createStub(ServarrTitleHolder::class);
        $holder->method('readHeldItem')->willReturn(Result::dependencyFailure('Radarr did not answer movie 55: timed out'));

        self::assertFalse($this->build(holder: $holder)->syncTitleFolderPath('/old', '/new'));
    }

    public function testSuccessfulFolderSyncRequestsARescanOfTheNewPath(): void
    {
        $this->withResolvedItem(55);
        $this->mediaRepository->method('findTitleByPath')->willReturn(Result::successWithArray([
            'id' => 10, 'servarr_title_id' => 55, 'connection_id' => 7,
        ]));
        $this->mediaRepository->method('updateTitlePathById')->willReturn(Result::successWithInt(1));
        $this->folderRenameProcessor->expects(self::once())->method('updateItemPath')
            ->with($this->context, 55, '/new', false)->willReturn(true);
        $this->commandProcessor->expects(self::once())->method('sendRescanCommand')
            ->with($this->context, 55, 'RescanMovie')->willReturn(true);

        self::assertTrue($this->build()->syncTitleFolderPath('/old', '/new'));
    }

    public function testFailedRescanDoesNotReportSuccess(): void
    {
        $this->withResolvedItem();
        $this->commandProcessor->expects(self::once())->method('sendRescanCommand')
            ->with($this->context, 55, 'RescanMovie')->willReturn(false);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('info');

        self::assertFalse($this->build($logger)->rescan(self::TITLE_PATH));
    }

    /** A rescan without a resolved identity sends no command. */
    #[DataProvider('unavailableRescans')]
    public function testUnavailableRescanSendsNoCommand(string $guard): void
    {
        $this->contextProcessor->method('create')->willReturn($guard === 'context' ? null : $this->context);
        $this->contextProcessor->method('extractExternalId')->willReturn($guard === 'external' ? null : '123');
        $this->titleResolver->method('resolve')->willReturn(Result::dependencyFailure('Unresolved'));
        $this->commandProcessor->expects(self::never())->method('sendRescanCommand');

        self::assertSame($guard === 'context', $this->build()->rescan(self::TITLE_PATH));
    }

    /** @return iterable<string, array{string}> */
    public static function unavailableRescans(): iterable
    {
        yield 'context' => ['context'];
        yield 'external' => ['external'];
        yield 'lookup' => ['lookup'];
    }

    public function testLidarrFolderSyncHonorsExternalOptOutAndPreservesFailure(): void
    {
        $context = new ServarrContext(
            ServarrTypeMeta::forType('lidarr') ?? self::fail('Unsupported fixture type.'),
            '/music/Artist/Album',
            'http://lidarr.invalid',
            'k',
            7,
            scanRequests: \App\Connections\Registry\ScanRequests::All,
        );
        $this->contextProcessor->method('create')->willReturn($context);
        $this->lidarrUpdateProcessor->expects(self::once())->method('syncFolderPath')
            ->with($context, '/old', '/new', false)->willReturn(false);
        $this->mediaRepository->expects(self::never())->method('findTitleByPath');

        self::assertFalse($this->build()->syncTitleFolderPath('/old', '/new', updateServarr: false));
    }

    public function testFolderSyncResolvesTheConnectionAtTheDestinationWhenTheOldPathIsUnsupported(): void
    {
        $this->contextProcessor->method('create')->willReturnCallback(
            fn(string $path): ?ServarrContext => $path === '/old' ? null : $this->context,
        );
        $this->mediaRepository->method('findTitleByPath')->willReturn(Result::successWithArray([
            'id' => 10, 'servarr_title_id' => 55, 'connection_id' => 7,
        ]));
        $this->mediaRepository->method('updateTitlePathById')->willReturn(Result::successWithInt(1));
        $this->folderRenameProcessor->expects(self::once())->method('updateItemPath')
            ->with($this->context, 55, '/new', false)->willReturn(true);

        self::assertTrue($this->build()->syncTitleFolderPath('/old', '/new', rescan: false));
    }

    /** Connection and title id one remain valid for an external folder update. */
    public function testFirstConnectionAndRemoteTitleIdsCanSync(): void
    {
        $this->context = new ServarrContext($this->context->getMeta(), '/old', 'http://host', 'k', 1, scanRequests: \App\Connections\Registry\ScanRequests::All);
        $this->contextProcessor->method('create')->willReturn($this->context);
        $this->mediaRepository->method('findTitleByPath')->willReturn(Result::successWithArray(['id' => 10, 'servarr_title_id' => 1, 'connection_id' => 1]));
        $this->mediaRepository->method('updateTitlePathById')->willReturn(Result::successWithInt(1));
        $this->folderRenameProcessor->expects(self::once())->method('updateItemPath')->with($this->context, 1, '/new', false)->willReturn(true);
        self::assertTrue($this->build()->syncTitleFolderPath('/old', '/new', rescan: false));
    }


    /** A zero connection id refuses the external move even when the destination resolves. */
    public function testZeroConnectionCannotWriteToAResolvedDestination(): void
    {
        $this->context = new ServarrContext($this->context->getMeta(), '/old', 'http://host', 'k', 0, scanRequests: \App\Connections\Registry\ScanRequests::All);
        $this->contextProcessor->method('create')->willReturn($this->context);
        $this->mediaRepository->method('findTitleByPath')->willReturn(Result::successWithArray(['id' => 10, 'servarr_title_id' => 1, 'connection_id' => 0]));
        $this->mediaRepository->method('updateTitlePathById')->willReturn(Result::successWithInt(1));
        $this->folderRenameProcessor->expects(self::never())->method('updateItemPath');
        self::assertFalse($this->build()->syncTitleFolderPath('/old', '/new', rescan: false));
    }

    /** A satellite repository whose library path rows read and hold none. */
    private static function noLibraryPathRows(): MediaManagerSatelliteRepository
    {
        $satellites = self::createStub(MediaManagerSatelliteRepository::class);
        $satellites->method('getLibraryPathConnections')->willReturn(Result::successWithArray([]));

        return $satellites;
    }
}
