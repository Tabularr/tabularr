<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Updates;

use App\Config\Cli\RunOptions;
use App\Config\Model\MediaKind;
use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\ServarrItemClient;
use App\Connections\Servarr\Clients\ServarrLookupClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Connections\Servarr\Updates\ServarrFolderRenameProcessor;
use App\Core\Http\HttpClient;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\ResultHandler;
use App\Library\Paths\MediaTypeClassifier;
use App\Library\Paths\TitlePathResolver;
use App\MediaManager\Models\MediaManagerFolderRename;
use App\MediaManager\Models\MediaManagerFolderRenameState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\CaseSensitiveFolder;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Covers renameTitleDirectory()'s branch logic (non-title skip, lookup failure,
 * empty-folder failure, no-op when folder already correct, dry-run, and the
 * success path) plus updateItemPath()'s PUT assembly. HTTP and lookup clients are
 * mocked at their boundaries, and the item client is real over the HTTP stub. The Servarr
 * rename path rules are real.
 */
final class ServarrFolderRenameProcessorTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @var array{url?: string, body?: array<array-key, mixed>} */
    private array $put = [];

    /** @var array<string, mixed> */
    private array $resolvedItem = [];

    /** @var list<string> The ids looked up for a folder's own id. */
    private array $foldersAsked = [];

    /** @return iterable<string, array{string, string}> */
    public static function externalIdFields(): iterable
    {
        yield 'Sonarr' => ['sonarr', 'tvdbId'];
        yield 'Radarr' => ['radarr', 'tmdbId'];
    }

    #[DataProvider('externalIdFields')]
    public function testSuggestedFolderUsesTheResolvedRecordsExternalIdWithoutAnotherItemRead(string $type, string $field): void
    {
        $context = $this->context($type);
        $lookup = $this->createMock(ServarrLookupClient::class);
        $lookup->expects(self::once())->method('getLookupItem')->with($context, '456')->willReturn(['folder' => 'New Folder']);
        $items = $this->createMock(ServarrItemClient::class);
        $items->expects(self::never())->method('getItem');
        $items->expects(self::never())->method('fetchItem');
        $items->expects(self::once())->method('putItem')->with($context, 5, [
            'id' => 5, $field => 456, 'path' => '/media/Series/New Folder', 'monitored' => false, 'tags' => [7],
        ], true)->willReturn(Result::successWithObject(\App\Connections\Servarr\Models\ServarrItemWrite::accepted([])));
        $classifier = self::createStub(MediaTypeClassifier::class);
        $classifier->method('getMediaKind')->willReturn($type === 'sonarr' ? MediaKind::Series : MediaKind::Movie);
        $titlePaths = self::createStub(TitlePathResolver::class);
        $titlePaths->method('getTitleFolderName')->willReturn('Old Folder');
        $logger = self::createStub(LoggerInterface::class);
        $processor = new ServarrFolderRenameProcessor(
            self::createStub(RunOptions::class),
            $logger,
            new ResultHandler($logger),
            $lookup,
            $items,
            $titlePaths,
            $classifier,
        );

        $renamed = $processor->renameTitleDirectory($context, [
            'id' => 5, $field => 456, 'path' => '/media/Series/Old Folder', 'monitored' => false, 'tags' => [7],
        ]);

        self::assertTrue($renamed->isSuccess());
        self::assertSame(['/media/Series/New Folder', 5], [$renamed->getValue()->newTitlePath, $renamed->getValue()->itemId]);
    }

    private function context(string $type = 'sonarr'): ServarrContext
    {
        /** @phpstan-ignore argument.type */
        return new ServarrContext(ServarrTypeMeta::forType($type), '/media/Series/Old Folder', 'http://host', 'api-key');
    }

    /**
     * @param array<string, mixed>|null $lookup      getLookupItem() result
     * @param array<string, mixed>|null $item        getItem() result
     * @param array{ok?: bool, status?: int, body?: string} $putResponse
     * @param array<array-key, array<string, mixed>|false|null>|null $byId Each lookup's answer by
     *        id in place of `$lookup`: a record, null for an empty answer, false for none
     */
    private function makeProcessor(
        ?MediaKind $mediaKind,
        ?array $lookup,
        string $currentFolder,
        bool $dryRun = false,
        ?array $item = null,
        array $putResponse = ['ok' => true],
        ?array $byId = null,
    ): ServarrFolderRenameProcessor {
        $this->resolvedItem = $item ?? [];
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('isDryRun')->willReturn($dryRun);

        $classifier = self::createStub(MediaTypeClassifier::class);
        $classifier->method('getMediaKind')->willReturn($mediaKind);

        $lookupClient = self::createStub(ServarrLookupClient::class);
        $lookupClient->method('getLookupItem')->willReturnCallback(
            static fn(ServarrContext $context, string $id): ?array => $byId === null ? $lookup : (is_array($byId[$id] ?? null) ? $byId[$id] : null),
        );
        $lookupClient->method('findLookupItem')->willReturnCallback(function (ServarrContext $context, string $id) use ($byId): Result {
            $this->foldersAsked[] = $id;
            $answer = $byId[$id] ?? null;

            return match (true) {
                $answer === false => Result::runtimeFailure('Main did not answer the lookup of tvdb id ' . $id . '.'),
                is_array($answer) => Result::successWithArray($answer),
                default => Result::noOp('Main found nothing for tvdb id ' . $id . '.'),
            };
        });

        $titlePathResolver = self::createStub(TitlePathResolver::class);
        $titlePathResolver->method('getTitleFolderName')->willReturn($currentFolder);

        $httpClient = self::createStub(HttpClient::class);
        $httpClient->method('get')->willReturn($item === null
            ? ['ok' => false, 'status' => 500, 'body' => '', 'error' => null, 'errno' => 0, 'content_type' => '']
            : ['ok' => true, 'status' => 200, 'body' => json_encode($item, JSON_THROW_ON_ERROR), 'error' => null, 'errno' => 0, 'content_type' => 'application/json']);
        $httpClient->method('put')->willReturnCallback(
            /** @param array<string, mixed> $jsonBody */
            function (string $url, array $headers, array $jsonBody = []) use ($putResponse): array {
                $this->put = ['url' => $url, 'body' => $jsonBody];
                return [
                    'ok'     => $putResponse['ok'] ?? true,
                    'status' => $putResponse['status'] ?? 200,
                    'body'   => $putResponse['body'] ?? '',
                    'error'  => null,
                    'errno'  => 0,
                    'content_type' => 'application/json',
                ];
            },
        );
        $logger = self::createStub(LoggerInterface::class);

        return new ServarrFolderRenameProcessor(
            $runOptions,
            $logger,
            new ResultHandler($logger),
            $lookupClient,
            new ServarrItemClient($logger, $httpClient, new ServarrFetchFailureTracker()),
            $titlePathResolver,
            $classifier,
        );
    }

    /**
     * The shapes Sonarr 4, Sonarr 5 and Radarr answered on 2026-11-13 for a deleted and a
     * replaced id.
     *
     * @return iterable<string, array{string, array<string, mixed>, ?array<string, mixed>, ?string, bool, ?string}>
     */
    public static function suggestionAnswers(): iterable
    {
        yield 'a held series' => ['sonarr', ['id' => 2, 'tvdbId' => 473779, 'status' => 'ended'], ['id' => 2, 'tvdbId' => 473779, 'folder' => 'Moone Boy (2012) {tvdb-473779}'], 'Moone Boy (2012) {tvdb-473779}', false, null];
        yield 'Sonarr still answers a deleted id' => ['sonarr', ['id' => 1, 'tvdbId' => 99999991, 'status' => 'deleted'], ['id' => 1, 'tvdbId' => 99999991, 'status' => 'deleted', 'folder' => '56 Days (2026) {tvdb-99999991}'], '56 Days (2026) {tvdb-99999991}', true, null];
        yield 'Radarr answers nothing for a deleted id' => ['radarr', ['id' => 1, 'tmdbId' => 999999991, 'status' => 'deleted'], null, null, true, null];
        yield 'the provider moved the id on' => ['sonarr', ['id' => 2, 'tvdbId' => 260871, 'status' => 'ended'], ['tvdbId' => 473779, 'folder' => 'Moone Boy (2012) {tvdb-473779}'], 'Moone Boy (2012) {tvdb-473779}', false, '473779'];
    }

    /**
     * @param array<string, mixed> $item
     * @param array<string, mixed>|null $lookup
     */
    #[DataProvider('suggestionAnswers')]
    public function testASuggestionSaysWhatTheMediaManagerHolds(string $type, array $item, ?array $lookup, ?string $folder, bool $gone, ?string $replacement): void
    {
        $sut = $this->makeProcessor(mediaKind: $type === 'sonarr' ? MediaKind::Series : MediaKind::Movie, lookup: $lookup, currentFolder: 'Old Folder');

        $suggestion = $sut->suggestFolder($this->context($type), $item)->getValue();

        self::assertSame(
            ['Old Folder', $folder, true, $type === 'sonarr' ? 'tvdb' : 'tmdb', \App\Core\Utils\Cast::toString($item['tvdbId'] ?? $item['tmdbId'] ?? ''), $gone, $replacement],
            [$suggestion->currentFolder, $suggestion->suggestedFolder, $suggestion->supported, $suggestion->idType, $suggestion->managerId, $suggestion->goneAtSource, $suggestion->replacementId],
        );
        self::assertSame([], $this->put);
    }

    /**
     * What Sonarr 5 and Radarr 6.3 answered on 2026-11-13. Each case holds the held item, the
     * folder and every lookup's answer by id, trimmed to the fields the suggestion reads. Only
     * a lookup that answers the folder's own id is a wrong title held.
     *
     * @return iterable<string, array{string, array<string, mixed>, string, array<array-key, array<string, mixed>|null>, ?string, string}>
     */
    public static function recordedFolderIds(): iterable
    {
        yield 'Romance, held as The Romance (2021)' => [
            'sonarr',
            ['id' => 14628, 'tvdbId' => 438923, 'title' => 'The Romance', 'year' => 2021, 'status' => 'ended'],
            'Romance (2002) {tvdb-475104}',
            [
                '438923' => ['id' => 14628, 'tvdbId' => 438923, 'title' => 'The Romance', 'year' => 2021, 'status' => 'ended', 'folder' => 'The Romance (2021) {tvdb-438923}'],
                '475104' => ['tvdbId' => 475104, 'title' => 'Romance', 'year' => 2002, 'status' => 'ended', 'folder' => 'Romance (2002) {tvdb-475104}'],
            ],
            'Romance (2002)',
            'The Romance (2021)',
        ];
        yield 'Save Your Last Dance for Me, held as Aim for the Ace!' => [
            'sonarr',
            ['id' => 14629, 'tvdbId' => 84821, 'title' => 'Aim for the Ace! (2004)', 'year' => 2004, 'status' => 'ended'],
            'Save Your Last Dance for Me (2004) {tvdb-475105}',
            [
                '84821'  => ['id' => 14629, 'tvdbId' => 84821, 'title' => 'Aim for the Ace! (2004)', 'year' => 2004, 'status' => 'ended', 'folder' => 'Aim for the Ace! (2004) (2004) {tvdb-84821}'],
                '475105' => ['tvdbId' => 475105, 'title' => 'Save the Last Dance For Me', 'year' => 2004, 'status' => 'ended', 'folder' => 'Save the Last Dance For Me (2004) {tvdb-475105}'],
            ],
            'Save the Last Dance For Me (2004)',
            'Aim for the Ace! (2004)',
        ];
        yield 'Moone Boy, a replaced id' => [
            'sonarr',
            ['id' => 12097, 'tvdbId' => 473779, 'title' => 'Moone Boy', 'year' => 2012, 'status' => 'ended'],
            'Moone Boy (2012) {tvdb-260871}',
            [
                '473779' => ['id' => 12097, 'tvdbId' => 473779, 'title' => 'Moone Boy', 'year' => 2012, 'status' => 'ended', 'folder' => 'Moone Boy (2012) {tvdb-473779}'],
                '260871' => ['tvdbId' => 473779, 'title' => 'Moone Boy', 'year' => 2012, 'status' => 'ended', 'folder' => 'Moone Boy (2012) {tvdb-473779}'],
            ],
            null,
            'Moone Boy (2012)',
        ];
        yield 'Magical Girl Lyrical Nanoha EXCEEDS, a replaced id' => [
            'sonarr',
            ['id' => 14683, 'tvdbId' => 483423, 'title' => 'Magical Girl Lyrical NANOHA EXCEEDS Gun Blaze Vengeance', 'year' => 2026, 'status' => 'continuing'],
            'Magical Girl Lyrical Nanoha EXCEEDS - Gun Blaze... (2026) {tvdb-458309}',
            [
                '483423' => ['id' => 14683, 'tvdbId' => 483423, 'title' => 'Magical Girl Lyrical NANOHA EXCEEDS Gun Blaze Vengeance', 'year' => 2026, 'folder' => 'Magical Girl Lyrical NANOHA EXCEEDS Gun Blaze V... (2026) {tvdb-483423}'],
                '458309' => ['tvdbId' => 483423, 'title' => 'Magical Girl Lyrical NANOHA EXCEEDS Gun Blaze Vengeance', 'year' => 2026, 'folder' => 'Magical Girl Lyrical NANOHA EXCEEDS Gun Blaze V... (2026) {tvdb-483423}'],
            ],
            null,
            'Magical Girl Lyrical NANOHA EXCEEDS Gun Blaze Vengeance (2026)',
        ];
        yield 'Receiver, a deleted id' => [
            'sonarr',
            ['id' => 8215, 'tvdbId' => 447826, 'title' => 'Receiver', 'year' => 2024, 'status' => 'ended'],
            'Receiver (2024) {tvdb-447835}',
            [
                '447826' => ['id' => 8215, 'tvdbId' => 447826, 'title' => 'Receiver', 'year' => 2024, 'status' => 'ended', 'folder' => 'Receiver (2024) {tvdb-447826}'],
                '447835' => null,
            ],
            null,
            'Receiver (2024)',
        ];
        yield 'Radarr holds a deleted id, and the folder names the live movie' => [
            'radarr',
            ['id' => 1, 'tmdbId' => 999999991, 'title' => 'Naruto OVA 9: Chunin Exam on Fire! and Naruto vs. Konohamaru!', 'year' => 2011, 'status' => 'deleted'],
            'Naruto OVA 9 Chunin Exam on Fire! and Naruto vs. Konohamaru! (2011) {tmdb-189349}',
            [
                '999999991' => null,
                '189349'    => ['tmdbId' => 189349, 'imdbId' => 'tt6163050', 'title' => 'Naruto OVA 9: Chunin Exam on Fire! and Naruto vs. Konohamaru!', 'year' => 2011, 'status' => 'released', 'folder' => 'Naruto OVA 9 Chunin Exam on Fire! and Naruto vs. Konohamaru! (2011) {tmdb-189349}'],
            ],
            'Naruto OVA 9: Chunin Exam on Fire! and Naruto vs. Konohamaru! (2011)',
            'Naruto OVA 9: Chunin Exam on Fire! and Naruto vs. Konohamaru! (2011)',
        ];
    }

    /**
     * @param array<string, mixed> $item
     * @param array<array-key, array<string, mixed>|null> $byId
     */
    #[DataProvider('recordedFolderIds')]
    public function testOnlyALookupAnsweringTheFoldersOwnIdIsAWrongTitleHeld(string $type, array $item, string $folder, array $byId, ?string $folderIdTitle, string $heldTitle): void
    {
        $kind = $type === 'sonarr' ? MediaKind::Series : MediaKind::Movie;
        $suggestion = $this->makeProcessor(mediaKind: $kind, lookup: null, currentFolder: $folder, byId: $byId)
            ->suggestFolder($this->context($type), $item)->getValue();

        self::assertSame($folderIdTitle, $suggestion->folderIdTitle);
        self::assertSame($folderIdTitle !== null, $suggestion->holdsAnotherTitle());
        self::assertSame($heldTitle, $suggestion->heldTitle);
        self::assertSame((string) array_key_last($byId), $suggestion->folderId);
        self::assertSame([(string) array_key_last($byId)], $this->foldersAsked);
    }

    /**
     * Rename Title Folders to Match Media Manager refuses a folder its media manager holds the wrong title for, in
     * a dry run and a real one, and never sends the path update.
     *
     * @param array<string, mixed> $item
     * @param array<array-key, array<string, mixed>|null> $byId
     */
    #[DataProvider('recordedFolderIds')]
    public function testARenameIsRefusedWhenTheMediaManagerHoldsAnotherTitle(string $type, array $item, string $folder, array $byId, ?string $folderIdTitle, string $heldTitle): void
    {
        self::assertNotSame('', $heldTitle);
        $kind = $type === 'sonarr' ? MediaKind::Series : MediaKind::Movie;
        foreach ([false, true] as $dryRun) {
            $this->put = [];
            $renamed = $this->makeProcessor($kind, null, $folder, $dryRun, ['path' => '/media/Series/Old Folder', ...$item], byId: $byId)
                ->renameTitleDirectory($this->context($type), $item);

            if ($folderIdTitle === null) {
                self::assertNotSame(MediaManagerFolderRenameState::HoldsAnotherTitle, $renamed->isSuccess() ? $renamed->getValue()->state : null);
                continue;
            }
            self::assertTrue($renamed->isSuccess());
            self::assertSame([null, MediaManagerFolderRenameState::HoldsAnotherTitle], [$renamed->getValue()->targetFolder, $renamed->getValue()->state]);
            self::assertSame($folderIdTitle, $renamed->getValue()->suggestion?->folderIdTitle);
            self::assertSame([], $this->put);
        }
    }

    public function testAFolderIdLookupThatGoesUnansweredFailsRatherThanRenaming(): void
    {
        $item = ['id' => 14628, 'tvdbId' => 438923, 'title' => 'The Romance', 'year' => 2021, 'status' => 'ended'];
        $sut = $this->makeProcessor(MediaKind::Series, null, 'Romance (2002) {tvdb-475104}', false, ['path' => '/media/Series/Old Folder', ...$item], byId: [
            '438923' => ['id' => 14628, 'tvdbId' => 438923, 'folder' => 'The Romance (2021) {tvdb-438923}'],
            '475104' => false,
        ]);

        $renamed = $sut->renameTitleDirectory($this->context(), $item);

        self::assertTrue($renamed->isFailure());
        self::assertSame("Could not look up the folder's own ID tvdb-475104", $renamed->getMessage());
        self::assertSame([], $this->put);
    }

    /** @return iterable<string, array{string, array<string, mixed>, array<array-key, array<string, mixed>|null>}> */
    public static function foldersNotLookedUpAgain(): iterable
    {
        $held = ['473779' => ['id' => 2, 'tvdbId' => 473779, 'folder' => 'Moone Boy (2012) {tvdb-473779}']];
        yield 'no id in the folder' => ['Moone Boy (2012)', ['tvdbId' => 473779], $held];
        yield 'the held id' => ['Moone Boy (2012) {tvdb-473779}', ['tvdbId' => 473779], $held];
        yield 'the replacement for a retired held id' => ['Moone Boy (2012) {tvdb-473779}', ['tvdbId' => 260871], ['260871' => ['tvdbId' => 473779, 'folder' => 'Moone Boy (2012) {tvdb-473779}']]];
        yield 'an id of another type' => ['Moone Boy (2012) {tmdb-56817}', ['tvdbId' => 473779], $held];
    }

    /**
     * @param array<string, mixed> $item
     * @param array<array-key, array<string, mixed>|null> $byId
     */
    #[DataProvider('foldersNotLookedUpAgain')]
    public function testAFolderWhoseIdNeedsNoCheckCostsNoSecondLookup(string $folder, array $item, array $byId): void
    {
        $suggestion = $this->makeProcessor(MediaKind::Series, null, $folder, byId: $byId)
            ->suggestFolder($this->context(), ['id' => 2, 'title' => 'Moone Boy', 'year' => 2012, ...$item])->getValue();

        self::assertFalse($suggestion->holdsAnotherTitle());
        self::assertSame([], $this->foldersAsked);
    }

    /** Lidarr's music, and any kind without a folder format, never reaches a lookup. */
    public function testMusicNeverLooksUpTheFoldersId(): void
    {
        $suggestion = $this->makeProcessor(MediaKind::Music, null, 'Artist {tvdb-1}', byId: [])
            ->suggestFolder($this->context('lidarr'), ['id' => 1, 'foreignArtistId' => 'abc'])->getValue();

        self::assertFalse($suggestion->supported);
        self::assertSame([], $this->foldersAsked);
    }

    public function testASuggestionThatCannotBeReadForALiveItemFails(): void
    {
        $sut = $this->makeProcessor(mediaKind: MediaKind::Movie, lookup: null, currentFolder: 'Old Folder');

        self::assertSame('Could not read the suggested title folder', $sut->suggestFolder($this->context('radarr'), ['id' => 1, 'tmdbId' => 5])->getMessage());
    }

    /** @return iterable<string, array{?MediaKind}> */
    public static function kindsWithoutAFolderRename(): iterable
    {
        yield 'music' => [MediaKind::Music];
        yield 'no kind' => [null];
    }

    #[DataProvider('kindsWithoutAFolderRename')]
    public function testSkipsAndSucceedsWhenPathIsNotSeriesOrMovie(?MediaKind $mediaKind): void
    {
        $sut = $this->makeProcessor(mediaKind: $mediaKind, lookup: null, currentFolder: 'Old Folder');

        self::assertTrue($sut->renameTitleDirectory($this->context(), ['id' => 5, 'tvdbId' => 1, 'tmdbId' => 1, ...$this->resolvedItem])->isSuccess());
        self::assertSame([], $this->put);
    }

    /** @return iterable<string, array{MediaKind}> */
    public static function kindsWithAFolderRename(): iterable
    {
        yield 'movie' => [MediaKind::Movie];
        yield 'series' => [MediaKind::Series];
    }

    #[DataProvider('kindsWithAFolderRename')]
    public function testReturnsFalseWhenLookupFails(MediaKind $mediaKind): void
    {
        $sut = $this->makeProcessor(mediaKind: $mediaKind, lookup: null, currentFolder: 'Old Folder');

        self::assertTrue($sut->renameTitleDirectory($this->context(), ['id' => 5, 'tvdbId' => 1, 'tmdbId' => 1, ...$this->resolvedItem])->isFailure());
    }

    public function testReturnsFalseWhenLookupFolderIsEmptyAndNoPathToDeriveFrom(): void
    {
        $sut = $this->makeProcessor(mediaKind: MediaKind::Series, lookup: ['folder' => '  '], currentFolder: 'Old Folder');

        self::assertTrue($sut->renameTitleDirectory($this->context(), ['id' => 5, 'tvdbId' => 1, 'tmdbId' => 1, ...$this->resolvedItem])->isFailure());
    }

    public function testSkipsWhenCurrentFolderAlreadyMatchesTargetFolder(): void
    {
        // Target derived from lookup folder equals the current folder → no PUT, success.
        $sut = $this->makeProcessor(
            mediaKind: MediaKind::Series,
            lookup: ['folder' => 'New Folder'],
            currentFolder: 'New Folder',
        );

        self::assertTrue($sut->renameTitleDirectory($this->context(), ['id' => 5, 'tvdbId' => 1, 'tmdbId' => 1, ...$this->resolvedItem])->isSuccess());
        self::assertSame([], $this->put);
    }

    public function testAFolderNamedWithAccentsAlreadyMatches(): void
    {
        $sut = $this->makeProcessor(
            mediaKind: MediaKind::Series,
            lookup: ['folder' => 'Shōgun (2024)'],
            currentFolder: 'Shōgun (2024)',
        );

        $result = $sut->renameTitleDirectory($this->context(), ['id' => 5, 'tvdbId' => 1, 'tmdbId' => 1, ...$this->resolvedItem]);

        self::assertTrue($result->isSuccess());
        self::assertSame(['Shōgun (2024)', MediaManagerFolderRenameState::AlreadyMatches], [$result->getValue()->targetFolder, $result->getValue()->state]);
        self::assertSame([], $this->put);
    }

    /**
     * An ID tag Sonarr or Radarr has no ID for is left out of the suggested folder, so a folder
     * without it matches, one with it gets the clean name, and the tag comes once the ID is known.
     */
    #[DataProvider('emptyIdTags')]
    public function testAnEmptyIdTagIsLeftOutOfTheSuggestedFolder(string $type, MediaKind $kind, string $given, string $current, string $expected, MediaManagerFolderRenameState $state): void
    {
        $sut = $this->makeProcessor(mediaKind: $kind, lookup: ['folder' => $given], currentFolder: $current, item: ['path' => '/media/Series/Old Folder']);

        $renamed = $sut->renameTitleDirectory($this->context($type), ['id' => 5, 'tvdbId' => 1, 'tmdbId' => 1, ...$this->resolvedItem])->getValue();

        self::assertSame([$expected, $state], [$renamed->targetFolder, $renamed->state]);
        self::assertSame($state === MediaManagerFolderRenameState::Requested ? '/media/Series/' . $expected : null, $this->put['body']['path'] ?? null);
    }

    /** @return iterable<string, array{string, MediaKind, string, string, string, MediaManagerFolderRenameState}> */
    public static function emptyIdTags(): iterable
    {
        $series = 'Hunter x Hunter (1999) {tvdb-79076}';
        yield 'a folder without the tag matches' => ['sonarr', MediaKind::Series, $series . ' {tmdb-}', $series, $series, MediaManagerFolderRenameState::AlreadyMatches];
        yield 'a folder that holds the tag gets the clean name' => ['sonarr', MediaKind::Series, $series . ' {tmdb-}', $series . ' {tmdb-}', $series, MediaManagerFolderRenameState::Requested];
        yield 'the tag comes once Sonarr knows the ID' => ['sonarr', MediaKind::Series, $series . ' {tmdb-46298}', $series, $series . ' {tmdb-46298}', MediaManagerFolderRenameState::Requested];
        yield 'a movie with no IMDb ID' => ['radarr', MediaKind::Movie, 'Film (2020) {tmdb-603} [imdbid-]', 'Film (2020)', 'Film (2020) {tmdb-603}', MediaManagerFolderRenameState::Requested];
    }

    public function testDerivesTargetFolderFromLookupPathBasenameWhenFolderMissing(): void
    {
        // No 'folder', so the basename of 'path' is used; it matches current folder → skip.
        $sut = $this->makeProcessor(
            mediaKind: MediaKind::Series,
            lookup: ['path' => '/data/Series/Derived Folder/'],
            currentFolder: 'Derived Folder',
        );

        self::assertTrue($sut->renameTitleDirectory($this->context(), ['id' => 5, 'tvdbId' => 1, 'tmdbId' => 1, ...$this->resolvedItem])->isSuccess());
        self::assertSame([], $this->put);
    }

    public function testDryRunReportsSuccessWithoutIssuingPut(): void
    {
        $sut = $this->makeProcessor(
            mediaKind: MediaKind::Series,
            lookup: ['folder' => 'New Folder'],
            currentFolder: 'Old Folder',
            dryRun: true,
        );

        self::assertTrue($sut->renameTitleDirectory($this->context(), ['id' => 5, 'tvdbId' => 1, 'tmdbId' => 1, ...$this->resolvedItem])->isSuccess());
        self::assertSame([], $this->put);
    }

    public function testSuccessPathPutsNewPathWithMoveFilesTrue(): void
    {
        $sut = $this->makeProcessor(
            mediaKind: MediaKind::Series,
            lookup: ['folder' => 'New Folder'],
            currentFolder: 'Old Folder',
            item: ['path' => '/media/Series/Old Folder'],
        );

        self::assertTrue($sut->renameTitleDirectory($this->context('sonarr'), ['id' => 5, 'tvdbId' => 1, 'tmdbId' => 1, ...$this->resolvedItem])->isSuccess());
        $put = $this->put;
        assert(isset($put['url'], $put['body']));
        self::assertSame('http://host/api/v3/series/5?moveFiles=true', $put['url']);
        // The PUT body carries the recomputed target path (sibling of the old folder).
        self::assertSame('/media/Series/New Folder', $put['body']['path']);
    }

    /** The caller hears of the new path right before the request goes, and never where none does, so it can write the move down first. */
    public function testTheCallerHearsOfTheNewPathBeforeTheRequestGoes(): void
    {
        /** @var list<array{string, bool}> $heard */
        $heard = [];
        $beforeRequest = function (string $newPath) use (&$heard): void {
            $heard[] = [$newPath, isset($this->put['url'])];
        };
        $item = ['id' => 5, 'tvdbId' => 1, 'tmdbId' => 1, ...$this->resolvedItem];
        $asks = $this->makeProcessor(MediaKind::Series, ['folder' => 'New Folder'], 'Old Folder', item: ['path' => '/media/Series/Old Folder']);
        self::assertTrue($asks->renameTitleDirectory($this->context(), $item, beforeRequest: $beforeRequest)->isSuccess());
        self::assertSame([['/media/Series/New Folder', false]], $heard);

        $heard = [];
        self::assertTrue($asks->moveTitleDirectory($this->context(), $item, 'Chosen', $beforeRequest)->isSuccess());
        self::assertSame(['/media/Series/Chosen'], array_column($heard, 0));

        $heard = [];
        $matches = $this->makeProcessor(MediaKind::Series, ['folder' => 'Old Folder'], 'Old Folder');
        self::assertTrue($matches->renameTitleDirectory($this->context(), $item, beforeRequest: $beforeRequest)->isSuccess());
        $dry = $this->makeProcessor(MediaKind::Series, ['folder' => 'New Folder'], 'Old Folder', dryRun: true);
        self::assertTrue($dry->renameTitleDirectory($this->context(), $item, beforeRequest: $beforeRequest)->isSuccess());
        self::assertSame([], $heard, 'no request goes');
    }

    public function testRenameMapsLocalDestinationBeforePuttingIt(): void
    {
        $base = $this->context();
        $context = new ServarrContext($base->getMeta(), $base->getTitlePath(), 'http://host', 'api-key', pathMappings: [
            ['remote' => '/remote/Series', 'local' => '/media/Series'],
        ]);
        $sut = $this->makeProcessor(MediaKind::Series, ['folder' => 'New Folder'], 'Old Folder', item: ['path' => '/remote/Series/Old Folder']);

        self::assertTrue($sut->renameTitleDirectory($context, ['id' => 5, 'tvdbId' => 1, 'tmdbId' => 1, ...$this->resolvedItem])->isSuccess());
        $put = $this->put;
        if (!isset($put['body'], $put['url'])) {
            self::fail('The rename sends no path update.');
        }
        self::assertSame('/remote/Series/New Folder', $put['body']['path']);
        self::assertStringEndsWith('?moveFiles=true', $put['url']);
    }

    /**
     * A move to a name Tabularr chose, for Shorten Long Paths for Windows, asks no lookup, sends
     * the item's mapped path with moveFiles, and names the ID the media manager holds the title
     * under, so the name can be kept on purpose against it.
     */
    public function testAMoveToAChosenNamePutsItsMappedPathWithMoveFiles(): void
    {
        $base = $this->context();
        $context = new ServarrContext($base->getMeta(), $base->getTitlePath(), 'http://host', 'api-key', pathMappings: [
            ['remote' => '/remote/Series', 'local' => '/media/Series'],
        ]);
        $sut = $this->makeProcessor(MediaKind::Series, null, 'Old Folder', item: ['path' => '/remote/Series/Old Folder']);

        $moved = $sut->moveTitleDirectory($context, ['id' => 5, 'tvdbId' => 442839, ...$this->resolvedItem], 'Old... (2024) {tvdb-442839}');

        self::assertTrue($moved->isSuccess(), $moved->getMessage());
        $rename = $moved->getValue();
        self::assertSame(MediaManagerFolderRenameState::Requested, $rename->state);
        self::assertSame(['/media/Series/Old... (2024) {tvdb-442839}', 5, 'tvdb-442839'], [$rename->newTitlePath, $rename->itemId, $rename->managerId]);
        $put = $this->put;
        if (!isset($put['body'], $put['url'])) {
            self::fail('The move sends no path update.');
        }
        self::assertSame('/remote/Series/Old... (2024) {tvdb-442839}', $put['body']['path']);
        self::assertSame('http://host/api/v3/series/5?moveFiles=true', $put['url']);
        self::assertSame([], $this->foldersAsked, 'a chosen name needs no lookup');
    }

    public function testADryRunMoveSendsNothingAndNamesTheNewPath(): void
    {
        $sut = $this->makeProcessor(MediaKind::Movie, null, 'Old Folder', dryRun: true);

        $moved = $sut->moveTitleDirectory($this->context('radarr'), ['id' => 9, 'tmdbId' => 603], 'Old... (1999) {tmdb-603}');

        self::assertTrue($moved->isSuccess());
        self::assertSame(['/media/Series/Old... (1999) {tmdb-603}', 'tmdb-603'], [$moved->getValue()->newTitlePath, $moved->getValue()->managerId]);
        self::assertSame([], $this->put);
    }

    /**
     * Sonarr and Radarr move a title folder onto a folder that is already there by moving its
     * files into that folder, replacing any file of the same name, as Radarr 6 did on a lab
     * guest. So a move or a rename whose new folder is taken asks nothing, in a dry run as well,
     * and a rename that changes only the letter case of the same folder still asks.
     *
     * @param 'move'|'rename' $how
     */
    #[DataProvider('folderMovesProvider')]
    public function testAFolderMoveOntoAFolderThatIsAlreadyThereAsksNothing(string $how, bool $dryRun): void
    {
        $root = $this->scratchLibrary();
        mkdir($root . '/Old Folder');
        mkdir($root . '/New Folder');
        file_put_contents($root . '/New Folder/Old Folder.mkv', 'a file a person keeps');
        $sut = $this->makeProcessor(MediaKind::Series, ['folder' => 'New Folder'], 'Old Folder', dryRun: $dryRun, item: ['path' => $root . '/Old Folder']);
        $context = new ServarrContext($this->context()->getMeta(), $root . '/Old Folder', 'http://host', 'api-key');

        $asked = $how === 'move'
            ? $sut->moveTitleDirectory($context, ['id' => 5, 'tvdbId' => 1, ...$this->resolvedItem], 'New Folder')
            : $sut->renameTitleDirectory($context, ['id' => 5, 'tvdbId' => 1, 'tmdbId' => 1, ...$this->resolvedItem]);

        self::assertTrue($asked->isFailure(), 'a move onto a folder that is there is refused');
        self::assertStringContainsString('"New Folder" is already there', $asked->getMessage());
        self::assertSame([], $this->put);
        self::assertSame('a file a person keeps', file_get_contents($root . '/New Folder/Old Folder.mkv'));
    }

    /** @return array<string, array{string, bool}> */
    public static function folderMovesProvider(): array
    {
        return [
            'a move'                => ['move', false],
            'a move in a dry run'   => ['move', true],
            'a rename'              => ['rename', false],
            'a rename in a dry run' => ['rename', true],
        ];
    }

    public function testAMoveThatChangesOnlyTheLetterCaseOfItsFolderStillAsks(): void
    {
        $root = $this->scratchLibrary();
        mkdir($root . '/Old Folder');
        $sut = $this->makeProcessor(MediaKind::Series, null, 'Old Folder', item: ['path' => $root . '/Old Folder']);
        $context = new ServarrContext($this->context()->getMeta(), $root . '/Old Folder', 'http://host', 'api-key');

        $moved = $sut->moveTitleDirectory($context, ['id' => 5, 'tvdbId' => 1, ...$this->resolvedItem], 'OLD Folder');

        self::assertTrue($moved->isSuccess(), $moved->getMessage());
        self::assertNotSame([], $this->put);
    }

    /**
     * On a disk that tells case apart, `OLD Folder` beside `Old Folder` is another title's folder,
     * and the media manager would move this title's files into it and replace files there.
     */
    public function testAMoveOntoAnotherFolderWhoseNameDiffersOnlyInLetterCaseAsksNothing(): void
    {
        $root = $this->scratchLibrary();
        if (HostPlatform::current()->hasCaseInsensitiveNames() || !CaseSensitiveFolder::make($root)) {
            self::markTestSkipped('This system reads two names that differ only in letter case as one.');
        }
        mkdir($root . '/Old Folder');
        mkdir($root . '/OLD Folder');
        $sut = $this->makeProcessor(MediaKind::Series, null, 'Old Folder', item: ['path' => $root . '/Old Folder']);
        $context = new ServarrContext($this->context()->getMeta(), $root . '/Old Folder', 'http://host', 'api-key');

        $moved = $sut->moveTitleDirectory($context, ['id' => 5, 'tvdbId' => 1, ...$this->resolvedItem], 'OLD Folder');

        self::assertTrue($moved->isFailure());
        self::assertSame([], $this->put);
    }

    /** A library folder of this test's own, removed after the test. */
    private function scratchLibrary(): string
    {
        return str_replace('\\', '/', $this->createTemporaryDirectory('folder-rename'));
    }

    public function testAMoveToANameWithAFolderInItIsRefused(): void
    {
        $sut = $this->makeProcessor(MediaKind::Series, null, 'Old Folder');

        self::assertTrue($sut->moveTitleDirectory($this->context(), ['id' => 5, 'tvdbId' => 1], '../Elsewhere')->isFailure());
        self::assertSame([], $this->put);
    }

    public function testRenameRefusesAmbiguousRemoteDestination(): void
    {
        $base = $this->context();
        $context = new ServarrContext($base->getMeta(), $base->getTitlePath(), 'http://host', 'api-key', pathMappings: [
            ['remote' => '/remote/Series', 'local' => '/media/Series'],
            ['remote' => '/other/Series', 'local' => '/media/Series'],
        ]);
        $sut = $this->makeProcessor(MediaKind::Series, ['folder' => 'New Folder'], 'Old Folder', item: ['path' => '/remote/Series/Old Folder']);

        self::assertTrue($sut->renameTitleDirectory($context, ['id' => 5, 'tvdbId' => 1, 'tmdbId' => 1, ...$this->resolvedItem])->isFailure());
        self::assertSame([], $this->put);
    }

    public function testReturnsFalseWhenPutFails(): void
    {
        $sut = $this->makeProcessor(
            mediaKind: MediaKind::Series,
            lookup: ['folder' => 'New Folder'],
            currentFolder: 'Old Folder',
            item: ['path' => '/media/Series/Old Folder'],
            putResponse: ['ok' => false, 'status' => 500, 'body' => 'err'],
        );

        self::assertTrue($sut->renameTitleDirectory($this->context(), ['id' => 5, 'tvdbId' => 1, 'tmdbId' => 1, ...$this->resolvedItem])->isFailure());
    }

    /** @return iterable<string, array{string, ?MediaKind, ?array<string, mixed>, string, bool, ?array<string, mixed>}> */
    public static function typedReportPaths(): iterable
    {
        yield 'unsupported kind' => ['kind', MediaKind::Music, null, 'Old', false, null];
        yield 'lookup failed' => ['failed', MediaKind::Series, null, 'Old', false, null];
        yield 'empty folder' => ['failed', MediaKind::Series, ['folder' => ''], 'Old', false, null];
        yield 'already matches' => ['unchanged', MediaKind::Series, ['folder' => 'New'], 'New', false, null];
        yield 'dry run' => ['dry', MediaKind::Series, ['folder' => 'New'], 'Old', true, null];
        yield 'already requested' => ['already requested', MediaKind::Series, ['folder' => 'New'], 'Old', false, ['path' => '/media/Series/New']];
        yield 'request accepted' => ['asked', MediaKind::Series, ['folder' => 'New'], 'Old', false, ['path' => '/media/Series/Old Folder']];
    }

    /**
     * @param array<string, mixed>|null $lookup
     * @param array<string, mixed>|null $item
     */
    #[DataProvider('typedReportPaths')]
    public function testTypedOutcomeNamesWhatTheRequestDid(string $path, ?MediaKind $kind, ?array $lookup, string $current, bool $dry, ?array $item): void
    {
        $result = $this->makeProcessor($kind, $lookup, $current, $dry, $item)->renameTitleDirectory($this->context(), ['id' => 5, 'tvdbId' => 1, 'tmdbId' => 1, ...$this->resolvedItem]);
        if ($path === 'failed') {
            self::assertTrue($result->isFailure());
            self::assertSame([], $this->put);
            return;
        }
        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(MediaManagerFolderRename::class, $outcome);
        self::assertSame($path === 'kind' ? null : 'New', $outcome->targetFolder);
        self::assertSame(match ($path) {
            'kind' => MediaManagerFolderRenameState::Unsupported, 'unchanged' => MediaManagerFolderRenameState::AlreadyMatches, 'already requested' => MediaManagerFolderRenameState::AlreadyRequested, default => MediaManagerFolderRenameState::Requested,
        }, $outcome->state);
        self::assertSame($path === 'asked', $this->put !== []);
    }

    // updateItemPath() directly

    public function testUpdateItemPathReturnsFalseWhenItemFetchFails(): void
    {
        $sut = $this->makeProcessor(mediaKind: MediaKind::Series, lookup: null, currentFolder: 'x', item: null);

        self::assertFalse($sut->updateItemPath($this->context(), 5, '/media/Series/New'));
        self::assertSame([], $this->put);
    }

    public function testUpdateItemPathIsNoOpWhenPathUnchanged(): void
    {
        $sut = $this->makeProcessor(
            mediaKind: MediaKind::Series,
            lookup: null,
            currentFolder: 'x',
            item: ['id' => 5, 'path' => '/media/Series/Same'],
        );

        self::assertTrue($sut->updateItemPath($this->context(), 5, '/media/Series/Same'));
        self::assertSame([], $this->put);
    }

    public function testUpdateItemPathDefaultsToMoveFilesFalse(): void
    {
        $sut = $this->makeProcessor(
            mediaKind: MediaKind::Series,
            lookup: null,
            currentFolder: 'x',
            item: ['id' => 9, 'path' => '/media/Series/Old'],
        );

        self::assertTrue($sut->updateItemPath($this->context('radarr'), 9, '/media/Series/New'));
        $put = $this->put;
        assert(isset($put['url'], $put['body']));
        self::assertSame('http://host/api/v3/movie/9?moveFiles=false', $put['url']);
        self::assertSame('/media/Series/New', $put['body']['path']);
    }

    /** A successful PUT preserves the resource and makes the next item read fresh. */
    public function testPathPutAuthenticatesAndInvalidatesTheCachedItem(): void
    {
        $http = $this->createMock(HttpClient::class);
        $old = ['id' => 1, 'path' => '/remote/Old', 'monitored' => true, 'tags' => [7]];
        $new = $old;
        $new['path'] = '/remote/New';
        $http->expects(self::exactly(2))->method('get')->willReturnOnConsecutiveCalls(
            ['ok' => true, 'status' => 200, 'body' => json_encode($old, JSON_THROW_ON_ERROR), 'error' => null],
            ['ok' => true, 'status' => 200, 'body' => json_encode($new, JSON_THROW_ON_ERROR), 'error' => null],
        );
        $http->expects(self::once())->method('put')->with(
            'http://host/api/v3/series/1?moveFiles=false',
            ['X-Api-Key: api-key'],
            $new,
        )
            ->willReturn(['ok' => true, 'status' => 202, 'body' => '', 'error' => null]);
        $logger = self::createStub(LoggerInterface::class);
        $items = new ServarrItemClient($logger, $http, new ServarrFetchFailureTracker());
        $processor = new ServarrFolderRenameProcessor(
            self::createStub(RunOptions::class),
            $logger,
            new ResultHandler($logger),
            self::createStub(ServarrLookupClient::class),
            $items,
            self::createStub(TitlePathResolver::class),
            self::createStub(MediaTypeClassifier::class),
        );
        self::assertTrue($processor->updateItemPath($this->context(), 1, '/remote/New'));
        self::assertSame($new, $items->getItem($this->context(), 1));
    }

    /** A padded folder name produces the same target as its trimmed lookup value. */
    public function testLookupFolderWhitespaceIsRemovedBeforeThePut(): void
    {
        $processor = $this->makeProcessor(MediaKind::Series, ['folder' => ' New Folder '], 'Old Folder', item: ['path' => '/media/Series/Old Folder']);
        self::assertTrue($processor->renameTitleDirectory($this->context(), ['id' => 1, 'tvdbId' => 1, 'tmdbId' => 1, ...$this->resolvedItem])->isSuccess());
        self::assertSame('/media/Series/New Folder', $this->put['body']['path'] ?? null);
    }

    /** A suggested folder that is not one folder name never reaches the media manager. */
    public function testASuggestedFolderThatIsNotOneNameIsRefused(): void
    {
        // A backslash is part of a folder name between a media manager and a Tabularr that both run on Linux.
        $windows = new ServarrContext($this->context()->getMeta(), '/media/Series/Old Folder', 'http://host', 'api-key', pathMappings: [['remote' => 'D:\\TV', 'local' => '/media/Series']]);
        foreach (['../../Outside (2020)' => $this->context(), 'Shows/Other (2020)' => $this->context(), 'Shows\\Other (2020)' => $windows, '..' => $this->context()] as $folder => $context) {
            $this->put = [];
            $sut = $this->makeProcessor(mediaKind: MediaKind::Series, lookup: ['folder' => $folder], currentFolder: 'Old Folder');

            self::assertTrue($sut->renameTitleDirectory($context, ['id' => 5, 'tvdbId' => 1, 'tmdbId' => 1, ...$this->resolvedItem])->isFailure(), $folder);
            self::assertSame([], $this->put, $folder);
        }
    }
}
