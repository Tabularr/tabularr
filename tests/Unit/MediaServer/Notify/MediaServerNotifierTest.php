<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Notify;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Config\Model\Library;
use App\Config\Model\LibraryKind;
use App\Config\Model\LibraryPath;
use App\Config\Registry\LibraryRegistry;
use App\Config\SettingsRegistry;
use App\Connections\Jellyfin\Clients\JellyfinFamilyApiClient;
use App\Connections\Jellyfin\Notify\JellyfinFamilyNotifyClient;
use App\Connections\Plex\Clients\PlexApiClient;
use App\Connections\Plex\Notify\PlexNotifyClient;
use App\Connections\Plex\Services\PlexSectionIndex;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionFailure;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaServer\Notify\LibraryScanAnswer;
use App\MediaServer\Notify\MediaServerNotifier;
use App\MediaServer\Notify\MediaServerNotifyClients;
use App\MediaServer\Notify\MediaServerUpdateType;
use App\MediaServer\Notify\RemovalLedgers;
use App\MediaServer\Notify\RequestPacer;
use App\MediaServer\Notify\ServerKeyReader;
use App\MediaServer\Notify\ServerKeys;
use App\MediaServer\Repositories\MediaServerItemCopyRepository;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\UnbrokenTimes;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\RecordingSleeper;
use Tests\Support\Temp\CreatesTemporaryDirectories;

#[AllowMockObjectsWithoutExpectations]
final class MediaServerNotifierTest extends TestCase
{
    use CreatesTemporaryDirectories;
    /** What the record of sent requests holds for a library scan of a whole Plex section. */
    private const string WHOLE_SECTION = 'the whole section';

    /** Real lock files, because they are what carries the gap between task workers. */
    private string $pacingDirectory;

    private SpyLogger $spyLogger;

    /** The clock a moved title's wait for Plex reads, which its sleep moves on. */
    private \Tests\Support\Clock\SettableMonotonicClock $moveClock;

    protected function setUp(): void
    {
        $this->pacingDirectory = $this->createTemporaryDirectory('notifier-pacing') . '/notifier-pacing';
        $this->spyLogger = new SpyLogger();
        $this->moveClock = new \Tests\Support\Clock\SettableMonotonicClock();
    }

    /** @return iterable<string, array{\App\Connections\Registry\ScanRequests, string, bool}> */
    public static function requestChoices(): iterable
    {
        foreach (\App\Connections\Registry\ScanRequests::cases() as $choice) {
            foreach (['copy', 'move', 'modified', 'delete', 'rescan', 'watch', 'manual', 'schedule', 'request'] as $source) {
                $expected = $source === 'request' || (in_array($source, ['watch', 'manual', 'schedule'], true)
                    ? $choice === \App\Connections\Registry\ScanRequests::All
                    : $choice->includesAppChanges());
                yield $choice->value . '/' . $source => [$choice, $source, $expected];
            }
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('requestChoices')]
    public function testConnectionChoiceFiltersEveryChangeSource(\App\Connections\Registry\ScanRequests $choice, string $source, bool $expected): void
    {
        $connection = new Connection(
            'server',
            'Server',
            'jellyfin',
            true,
            'host',
            8096,
            false,
            '',
            'key',
            '',
            [['remote' => '/srv/media', 'local' => 'C:/media']],
            scanRequests: $choice,
        );
        [$notifier, , $client, $config] = $this->notifier([$connection]);
        $config->method('settingBool')->willReturnCallback(static function (string $key): bool {
            self::fail('Notification must not read a retired scanning switch: ' . $key);
        });
        $client->expects($expected ? self::once() : self::never())->method('notifyLibraryUpdates')->willReturn(Result::success());
        match ($source) {
            'copy' => $notifier->afterCopy(['C:/media/Show/episode.mkv']),
            'move' => $notifier->afterMoveOrRename([['kind' => 'file', 'oldPath' => 'C:/media/Old/episode.mkv', 'newPath' => 'C:/media/Show/episode.mkv']], true),
            'modified' => $notifier->afterInPlaceChange(['C:/media/Show/episode.mkv']),
            'delete' => $notifier->afterDelete(['C:/media/Show'], []),
            'request' => $notifier->rescanOnRequest(['C:/media/Show/episode.mkv']),
            'rescan' => self::assertSame($expected ? ['C:/media/Show'] : [], $notifier->rescanTitlesFor('server', ['C:/media/Show'])),
            default => $notifier->afterScanLedger(['C:/media/Show'], $source),
        };
    }

    /**
     * A follow-up read's request names the title folder as Modified and goes to the connection
     * whose read found the title, not to every server covering the folder.
     */
    public function testAFollowUpRescanAsksOnlyTheNamedConnectionForTheTitleFolder(): void
    {
        [$notifier, $plex, $jellyfin] = $this->notifier([
            $this->connection('plex', 'plex'),
            $this->connection('jellyfin', 'jellyfin'),
            $this->connection('emby', 'emby'),
        ]);
        $plex->expects(self::never())->method('refreshSectionPath');
        $jellyfin->expects(self::once())->method('notifyLibraryUpdates')->with(
            'http://jellyfin',
            'token',
            [['path' => '/srv/media/Show', 'type' => MediaServerUpdateType::Modified]],
        )->willReturn(Result::success());

        self::assertSame(['C:/media/Show'], $notifier->rescanTitlesFor('jellyfin', ['C:/media/Show', '']));
        self::assertSame([], $notifier->rescanTitlesFor('missing', ['C:/media/Show']));
    }

    /**
     * A folder a copy waited in before Tabularr gave such folders an `.ignore` file, which Emby on
     * Windows lists, gets its first `.ignore` file, and Emby on Windows alone is sent one library scan
     * of the title's folder, never a metadata refresh, so it drops the copy. Emby on Linux, Jellyfin,
     * and Plex never list such a copy, an Emby whose answer names no system is not known to, and an
     * Emby whose Scan Requests are off is sent nothing, so none of them is asked.
     */
    public function testOnlyEmbyOnWindowsIsSentALibraryScanOfATitleWhoseWaitingFolderGotItsIgnoreFile(): void
    {
        $ids = ['plex', 'jellyfin', 'emby', 'embylinux', 'embyunsaid', 'embyoff'];
        [$notifier, $plex, $jellyfin] = $this->notifier([
            $this->connection('plex', 'plex'),
            $this->connection('jellyfin', 'jellyfin'),
            $this->connection('emby', 'emby'),
            $this->connection('embylinux', 'emby'),
            $this->connection('embyunsaid', 'emby'),
            $this->connection('embyoff', 'emby', false),
        ], new LibraryPath('C:/media', 'series', 2, null, false, $ids), held: ['C:/media/Show' => 'series']);
        $asked = [];
        $jellyfin->method('getOperatingSystem')->willReturnCallback(static function (string $baseUrl) use (&$asked): Result {
            $asked[] = $baseUrl;

            return Result::successWithString(match ($baseUrl) {
                'http://emby', 'http://embyoff' => 'Windows',
                'http://embylinux' => 'Linux',
                default => '',
            });
        });
        $plex->expects(self::never())->method('refreshSectionPath');
        $sent = [];
        $jellyfin->method('notifyLibraryUpdates')->willReturnCallback(static function (string $baseUrl, string $token, array $updates) use (&$sent): Result {
            $sent[] = [$baseUrl, array_column($updates, 'path')];

            return Result::success();
        });

        self::assertCount(1, $notifier->afterWaitingFoldersMarked(['C:/media/Show', 'C:/media/Show']));
        self::assertSame([['http://emby', ['/srv/media/Show']]], $sent);
        self::assertNotContains('http://jellyfin', $asked, 'Jellyfin is never asked which system it runs on.');
        self::assertNotSame([], array_filter($this->spyLogger->messagesAt(LogLevel::Notice), static fn(string $line): bool => str_contains($line, 'Embyunsaid')), 'An Emby that does not say which system it runs on is named.');
    }

    /**
     * A title's folder that is another library's own folder on Jellyfin or Emby is asked for, because
     * the notifier names it as the title's folder, whichever folder of the title changed. Before 818
     * nothing was sent, and the follow-up read did not count the title as asked about.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('jellyfinAndEmby')]
    public function testATitleFolderThatIsAnotherLibrarysOwnFolderIsAskedFor(string $type): void
    {
        [$notifier, , $server] = $this->notifier([$this->connection($type, $type)], new LibraryPath('C:/media', 'series', 1, null, false, [$type]), jellyfinFolders: ['/srv/media', '/srv/media/Show'], held: ['C:/media/Show' => 'series']);
        $sent = [];
        $server->method('notifyLibraryUpdates')->willReturnCallback(static function (string $baseUrl, string $token, array $updates) use (&$sent): Result {
            $sent[] = array_column($updates, 'path');

            return Result::success();
        });

        self::assertSame(['C:/media/Show'], $notifier->rescanTitlesFor($type, ['C:/media/Show']));
        $notifier->afterInPlaceChange(['C:/media/Show/Season 01/S01E01.mkv']);

        $whole = $type === 'emby' ? [['/srv/media', '/srv/media/Show']] : [];
        self::assertSame([['/srv/media/Show'], ...$whole, ['/srv/media/Show/Season 01'], ...$whole], $sent);
    }

    /**
     * Work that waits for a server to read a change is told for each title folder whether the server
     * was asked, and why not, so it waits for nothing the server will never read.
     */
    public function testEachTitleIsAnsweredWhetherTheServerWasAskedToScanIt(): void
    {
        $jellyfin = $this->connection('jellyfin', 'jellyfin');
        $show = ['C:/media/Show'];

        self::assertSame(['C:/media/Show' => LibraryScanAnswer::Sent], $this->askToScan([$jellyfin], $show));
        self::assertSame(['C:/media/Show' => LibraryScanAnswer::ScanRequestsOff], $this->askToScan([$this->connection('jellyfin', 'jellyfin', false)], $show));
        self::assertSame(['C:/media/Show' => LibraryScanAnswer::ConnectionOff], $this->askToScan([], $show));
        self::assertSame(['C:/media/Show' => LibraryScanAnswer::NotOnLibraryPath], $this->askToScan([$jellyfin], $show, path: new LibraryPath('C:/media', 'series', 1, null, false, ['plex'])));
        self::assertSame(
            ['C:/media/Show' => LibraryScanAnswer::Sent, 'C:/media/Alone' => LibraryScanAnswer::Sent],
            $this->askToScan([$jellyfin], ['C:/media/Show', 'C:/media/Alone'], ['/srv/media/Alone']),
            'A library over one title is sent one library scan at the end of the run.',
        );
        self::assertSame(['C:/media/Show' => LibraryScanAnswer::NoLibrary], $this->askToScan([$this->connection('plex', 'plex')], $show, id: 'plex'));
        // Plex is asked in the library whose own folder the series is and in the one that holds every
        // series (824, guest 1580).
        $plex = [$this->connection('plex', 'plex')];
        self::assertSame(['C:/media/Show' => LibraryScanAnswer::Sent], $this->askToScan($plex, $show, id: 'plex', sections: [['/srv/media'], ['/srv/media/Show']]));
        // A Plex library can have one folder inside another, and then the series folder between them is
        // not asked for in it, whatever the other libraries are asked.
        self::assertSame(['C:/media/Show' => LibraryScanAnswer::HoldsLibraryFolder], $this->askToScan($plex, $show, id: 'plex', sections: [['/srv/media', '/srv/media/Show/Season 01'], ['/srv']]));
        self::assertSame(['C:/media/Show' => LibraryScanAnswer::Refused], $this->askToScan([$jellyfin], $show, answer: Result::runtimeFailure('HTTP 500')->withFailureReason(ConnectionFailure::ServiceError)));
        self::assertSame(['C:/media/Show' => LibraryScanAnswer::ServerAway], $this->askToScan([$jellyfin], $show, answer: Result::runtimeFailure('refused')->withFailureReason(ConnectionFailure::Refused)));
        // A title that is new to the server is reached by the one library scan at the end of the run.
        self::assertSame(['C:/media/New' => LibraryScanAnswer::Refused], $this->askToScan([$jellyfin], ['C:/media/New'], answer: Result::runtimeFailure('HTTP 500')));
    }

    /**
     * What the notifier answers for the titles when one server is asked for a library scan of each.
     *
     * @param list<Connection> $connections
     * @param list<string> $titles
     * @param list<string> $folders the library folders of the Jellyfin server
     * @param Result<mixed>|null $answer what the Jellyfin server answers
     * @param list<list<string>> $sections the own folders of each Plex library
     * @return array<string, \App\MediaServer\Notify\LibraryScanAnswer>
     */
    private function askToScan(array $connections, array $titles, array $folders = ['/srv/media'], ?Result $answer = null, ?LibraryPath $path = null, string $id = 'jellyfin', array $sections = [['/srv/other']]): array
    {
        [$notifier, $plex, $server] = $this->notifier(
            $connections,
            $path ?? new LibraryPath('C:/media', 'series', 1, null, false, ['jellyfin', 'plex']),
            jellyfinFolders: $folders,
            held: ['C:/media/Show' => 'series', 'C:/media/Alone' => 'series'],
        );
        $plex->method('getSections')->willReturn(Result::successWithArray(array_map(
            static fn(int $number, array $folders): array => ['key' => (string) ($number + 7), 'Location' => array_map(static fn(string $folder): array => ['path' => $folder], $folders)],
            array_keys($sections),
            $sections,
        )));
        $plex->method('refreshSectionPath')->willReturn(Result::success());
        $server->method('notifyLibraryUpdates')->willReturn($answer ?? Result::success());

        return $notifier->askToScanTitles($id, $titles);
    }

    /** A title folder that is no longer on the disk is no request, while its library's folder is there. */
    public function testATitleFolderThatIsGoneIsNotAskedAbout(): void
    {
        $root = str_replace('\\', '/', $this->createTemporaryDirectory('gone-title'));
        [$notifier, , $server] = $this->notifier([$this->connection('jellyfin', 'jellyfin')], new LibraryPath($root, 'series', 1, null, false, ['jellyfin']));
        $server->expects(self::never())->method('notifyLibraryUpdates');

        self::assertSame([$root . '/Show' => LibraryScanAnswer::FolderGone], $notifier->askToScanTitles('jellyfin', [$root . '/Show']));
    }

    /**
     * A title folder that is gone and was also another library's own folder is one library scan of the
     * library that holds the title, whichever work found it gone, because Jellyfin answers a library scan
     * of the gone folder by reading the whole library that holds it once more (lab guest 1580, 824). A
     * folder that still stands after its one video was deleted is no gone folder, so both libraries are
     * asked for it.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('jellyfinAndEmby')]
    public function testAGoneFolderThatWasAnotherLibrarysOwnFolderScansTheLibraryThatHoldsItAlone(string $type): void
    {
        $root = \App\Core\Utils\PathNormalizer::normalize($this->createTemporaryDirectory('gone-own-folder'));
        mkdir($root . '/Emptied');
        $connection = new Connection($type, ucfirst($type), $type, true, $type, 1, false, '', 'token', '', pathMappings: [['remote' => '/srv/media', 'local' => $root]], scanRequests: \App\Connections\Registry\ScanRequests::All);
        [$notifier, , $server] = $this->notifier([$connection], new LibraryPath($root, 'series', 1, null, false, [$type]), jellyfinFolders: [['/srv/media'], ['/srv/media/Show'], ['/srv/media/Emptied']]);
        $sent = [];
        $server->method('notifyLibraryUpdates')->willReturnCallback(static function (string $baseUrl, string $token, array $updates) use (&$sent): Result {
            $sent[] = array_column($updates, 'path');

            return Result::success();
        });

        $notifier->afterScanLedger([], 'manual', goneFiles: [$root . '/Show/Season 01/S01E01.mkv']);
        self::assertSame([['/srv/media']], $sent, 'A library scan found it gone.');

        $sent = [];
        $notifier->afterScanLedger([$root . '/Show'], 'manual', goneFiles: [$root . '/Show/Season 01/S01E01.mkv']);
        self::assertSame([['/srv/media']], $sent, 'The ledger of the library scan names it too.');

        $sent = [];
        $notifier->afterDelete([$root . '/Show'], [$root . '/Show/Season 01/S01E01.mkv']);
        self::assertSame([['/srv/media']], $sent, 'A task deleted it.');

        $sent = [];
        $notifier->afterDelete([$root . '/Emptied/Emptied.mkv'], [$root . '/Emptied/Emptied.mkv']);
        self::assertSame([['/srv/media/Emptied'], ['/srv/media']], $sent, 'The folder stands.');
    }

    /**
     * A title folder Tabularr renamed whole is written down for Plex alone, so a later read that still
     * sees a file there has Plex drop it. A renamed file, a season folder, and a folder that another app
     * renamed on its own, which reaches the servers from a scan's ledger, are not (806 5 D).
     */
    public function testOnlyATitleFolderTabularrMovedWholeIsRememberedAndOnlyForPlex(): void
    {
        $left = new \ArrayObject();
        $this->leftFolders = $this->leftFolderSpy($left);
        $path = new LibraryPath('C:/media', 'series', 1, null, false, ['jellyfin', 'plex']);
        [$notifier, $plex, $jellyfin] = $this->notifier([$this->connection('plex', 'plex'), $this->connection('jellyfin', 'jellyfin')], $path);
        $plex->method('getSections')->willReturn(Result::successWithArray([['key' => '7', 'Location' => [['path' => '/srv/media']]]]));
        $plex->method('refreshSectionPath')->willReturn(Result::success());
        $jellyfin->method('notifyLibraryUpdates')->willReturn(Result::success());

        $notifier->afterMoveOrRename([
            ['kind' => 'file', 'oldPath' => 'C:/media/A/a.mkv', 'newPath' => 'C:/media/B/a.mkv'],
            ['kind' => 'folder', 'oldPath' => 'C:/media/Show/Season 1', 'newPath' => 'C:/media/Show/Season 01'],
        ], true);
        $notifier->afterScanLedger(['C:/media/Renamed'], 'watch', ['C:/media/By Sonarr' => ['C:/media/Renamed']]);
        self::assertSame([], $left->getArrayCopy());

        $notifier->afterMoveOrRename([['kind' => 'folder', 'oldPath' => 'C:/media/Old', 'newPath' => 'C:/media/New']], true);
        self::assertSame([['record', 'plex', 'C:/media/Old', 'C:/media/New']], $left->getArrayCopy());
    }

    /**
     * The one library scan of the folder a title left goes to Plex only while that folder is gone from
     * the disk, the title's new folder is there, and the library folder answers. Plex is read only then.
     */
    public function testALeftFolderIsAskedAboutOnlyWhileItIsGoneFromTheDisk(): void
    {
        $root = str_replace('\\', '/', $this->createTemporaryDirectory('left-folder'));
        mkdir($root . '/New');
        $left = new \ArrayObject();
        $this->leftFolders = $this->leftFolderSpy($left);
        $connection = new Connection('plex', 'Plex', 'plex', true, 'plex', 32400, false, '', 'token', '', scanRequests: \App\Connections\Registry\ScanRequests::App);
        [$notifier, $plex] = $this->notifier([$connection], new LibraryPath($root, 'series', 1, null, false, ['plex']), items: [$root . '/New' => ['900']]);
        $plex->method('getSections')->willReturn(Result::successWithArray([['key' => '7', 'Location' => [['path' => $root]]]]));
        $reads = 0;
        $plex->method('getMetadata')->willReturnCallback(static function () use (&$reads, $root): Result {
            $reads++;

            return Result::successWithArray(['type' => 'movie', 'librarySectionID' => 7, 'Media' => [['Part' => [['file' => $root . '/New/a.mkv'], ['file' => $root . '/Old/a.mkv']]]]]);
        });
        $plex->expects(self::once())->method('refreshSectionPath')->with('http://plex', 'token', '7', $root . '/Old')->willReturn(Result::success());

        mkdir($root . '/Old');
        self::assertFalse($notifier->dropLeftFolder('plex', $root . '/Old', $root . '/New'), 'The folder is there again.');
        self::assertSame([['forget', 'plex', $root . '/Old']], $left->getArrayCopy());
        rmdir($root . '/Old');
        self::assertFalse($notifier->dropLeftFolder('plex', $root . '/Old', $root . '/Elsewhere'), 'The title is not where it went.');
        self::assertFalse($notifier->dropLeftFolder('plex', $root . '/Old/Season 01', $root . '/New/Season 01'), 'A season folder is no title folder.');
        self::assertSame(0, $reads);

        self::assertTrue($notifier->dropLeftFolder('plex', $root . '/Old', $root . '/New'));
        self::assertSame(1, $reads);
        self::assertSame(['forget', 'plex', $root . '/Old'], $left->getArrayCopy()[count($left) - 1]);
    }

    /**
     * At the end of a run Plex is asked soon about the folder a title left only where a video of the title
     * has an identical copy, and only once the run sent its library scans. The other title's folder waits
     * for a read that sees a file there, so it costs Plex no request.
     */
    public function testOnlyTheFolderOfATitleWithACopiedVideoIsAskedAboutAfterTheRun(): void
    {
        $left = new \ArrayObject();
        $this->leftFolders = $this->leftFolderSpy($left);
        $this->copiedFrom = ['C:/media/Copied'];
        [$notifier, $plex] = $this->notifier([$this->connection('plex', 'plex')], new LibraryPath('C:/media', 'series', 1, null, false, ['plex']));
        $plex->method('getSections')->willReturn(Result::successWithArray([['key' => '7', 'Location' => [['path' => '/srv/media']]]]));
        $plex->expects(self::never())->method('getMetadata');
        $plex->method('refreshSectionPath')->willReturnCallback(static function (string ...$with) use ($left): Result {
            $left->append(['library scan', $with[3]]);

            return Result::success();
        });
        $changes = [
            ['kind' => 'folder', 'oldPath' => 'C:/media/Copied', 'newPath' => 'C:/media/Copied New'],
            ['kind' => 'folder', 'oldPath' => 'C:/media/Alone', 'newPath' => 'C:/media/Alone New'],
        ];

        $notifier->beginRun();
        $notifier->afterMoveOrRename($changes, true);
        self::assertNotContains('askSoon', array_column($left->getArrayCopy(), 0), 'The run goes on.');
        $notifier->endRun();
        $calls = array_values($left->getArrayCopy());
        self::assertSame([['askSoon', 'plex', 'C:/media/Copied']], array_slice($calls, -1));
        self::assertCount(1, array_keys(array_column($calls, 0), 'askSoon', true));
        self::assertContains('library scan', array_column($calls, 0));

        $left->exchangeArray([]);
        $notifier->afterMoveOrRename([$changes[0]], true);
        self::assertSame([['askSoon', 'plex', 'C:/media/Copied']], array_slice(array_values($left->getArrayCopy()), -1), 'A move outside a run is asked about too.');
    }

    /** While Plex lists a file at the old folder alone, a title with a copied video is asked about again and any other waits for a read. */
    public function testAFolderPlexIsNotDoneWithIsAskedAboutAgainOnlyForACopiedVideo(): void
    {
        $root = str_replace('\\', '/', $this->createTemporaryDirectory('left-folder-again'));
        mkdir($root . '/New');
        $left = new \ArrayObject();
        $this->leftFolders = $this->leftFolderSpy($left);
        [$notifier, $plex] = $this->notifier([$this->connection('plex', 'plex')], new LibraryPath($root, 'series', 1, null, false, ['plex']), items: [$root . '/New' => ['900']]);
        $plex->method('getSections')->willReturn(Result::successWithArray([['key' => '7', 'Location' => [['path' => '/srv/media'], ['path' => $root]]]]));
        $plex->method('getMetadata')->willReturn(Result::successWithArray(['type' => 'movie', 'librarySectionID' => 7, 'Media' => [['Part' => [['file' => $root . '/Old/a.mkv']]]]]));
        $plex->expects(self::never())->method('refreshSectionPath');

        self::assertFalse($notifier->dropLeftFolder('plex', $root . '/Old', $root . '/New'));
        $this->copiedFrom = [$root . '/Old'];
        self::assertFalse($notifier->dropLeftFolder('plex', $root . '/Old', $root . '/New'));

        self::assertSame([['wait', 'plex', $root . '/Old'], ['askAgain', 'plex', $root . '/Old']], $left->getArrayCopy());
    }

    /** @var list<string> The folders left by a title one of whose videos has an identical copy. */
    private array $copiedFrom = [];

    private ?\App\MediaServer\Repositories\MediaServerLeftFolderRepository $leftFolders = null;

    /** @param \ArrayObject<int, list<string>> $calls */
    private function leftFolderSpy(\ArrayObject $calls): \App\MediaServer\Repositories\MediaServerLeftFolderRepository
    {
        $left = self::createStub(\App\MediaServer\Repositories\MediaServerLeftFolderRepository::class);
        $left->method('holdsACopiedVideo')->willReturnCallback(fn(string $from): Result => Result::successWithBool(in_array($from, $this->copiedFrom, true)));
        foreach (['record', 'forget', 'wait', 'askSoon', 'askAgain'] as $method) {
            $left->method($method)->willReturnCallback(static function (?string ...$with) use ($calls, $method): Result {
                $calls->append([$method, ...array_values(array_filter($with, is_string(...)))]);

                return Result::success();
            });
        }

        return $left;
    }

    /** @return iterable<string, array{string}> */
    public static function jellyfinAndEmby(): iterable
    {
        yield 'Jellyfin' => ['jellyfin'];
        yield 'Emby' => ['emby'];
    }

    /**
     * Titles whose files took other numbers are sent a library scan of their folder, which lists each
     * file under its new number in Plex 1.43.6.11212, and a follow-up read sends the same.
     */
    public function testRenumberedTitlesAreSentALibraryScan(): void
    {
        [$notifier, $plex] = $this->notifier([$this->connection('plex', 'plex')]);
        $plex->method('getSections')->willReturn(Result::successWithArray([['key' => '7', 'Location' => [['path' => '/srv/media']]]]));
        $asked = [];
        $plex->method('refreshSectionPath')->willReturnCallback(static function (string $baseUrl, string $token, string $sectionKey, string $path, mixed ...$more) use (&$asked): Result {
            $asked[] = [$path, $more];

            return Result::success();
        });

        $notifier->afterRenumber(['C:/media/Show']);
        self::assertSame(['C:/media/Show'], $notifier->rescanTitlesFor('plex', ['C:/media/Show']));

        self::assertSame([['/srv/media/Show', []], ['/srv/media/Show', []]], $asked);
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->pacingDirectory)) {
            return;
        }

        foreach (scandir($this->pacingDirectory) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                unlink($this->pacingDirectory . '/' . $entry);
            }
        }
    }

    private function ledgers(): RemovalLedgers
    {
        return new RemovalLedgers($this->pacingDirectory . '-owed', $this->spyLogger);
    }

    /**
     * A connection whose server names the library's folder `$remote`, so two connections to one
     * server ask it for different folders.
     */
    private function connectionAt(string $id, string $type, string $remote): Connection
    {
        return new Connection(id: $id, name: ucfirst($id), type: $type, enabled: true, address: $id, port: 1, ssl: false, baseUrl: '', apiKey: 'token', webUrl: '', pathMappings: [['remote' => $remote, 'local' => 'C:/media']], scanRequests: \App\Connections\Registry\ScanRequests::All);
    }

    private function connection(string $id, string $type, bool $notify = true): Connection
    {
        return new Connection(
            id: $id,
            name: ucfirst($id),
            type: $type,
            enabled: true,
            address: $id,
            port: 1,
            ssl: false,
            baseUrl: '',
            apiKey: 'token',
            webUrl: '',
            pathMappings: [['remote' => '/srv/media', 'local' => 'C:/media']],
            scanRequests: $notify ? \App\Connections\Registry\ScanRequests::All : \App\Connections\Registry\ScanRequests::Off,
        );
    }

    /**
     * The library path every test notifies about. It names every media server the tests
     * build unless `$ids` says otherwise, because a path that names none is served by none.
     *
     * @param list<string> $ids
     */
    private function libraryPath(array $ids = ['app', 'emby', 'jellyfin', 'movies', 'plex', 'server', 'shows']): LibraryPath
    {
        return new LibraryPath('C:/media', 'series', 2, null, false, $ids);
    }

    /**
     * @param list<Connection> $connections
     * @param (callable(): int)|null $gapSource The pacing gap, re-read on every dispatch.
     * @param (callable(Connection): string)|null $baseUrlSource Defaults to one URL per connection id.
     * @param array<string, string> $serverIds The id each connection's server answered with, by connection id.
     * @param list<string>|list<list<string>> $jellyfinFolders The folders of Jellyfin's and Emby's one library, or of each of their libraries.
     * @param \App\Core\Files\FolderTimes|null $folderTimes What sets the times of a moved folder, a real one by default.
     * @param array<string, string> $held The kind of each title folder every server held at its last reading.
     * @param array<string, list<string>> $items The IDs of the items every server held of each title folder.
     * @return array{MediaServerNotifier, PlexApiClient&MockObject, JellyfinFamilyApiClient&MockObject, Config&Stub, RecordingSleeper}
     */
    private function notifier(
        array $connections,
        ?LibraryPath $libraryPath = null,
        bool $dryRun = false,
        bool $scanNotify = false,
        ?callable $gapSource = null,
        ?callable $baseUrlSource = null,
        ?LibraryRegistry $libraryRegistry = null,
        ?MediaServerItemCopyRepository $copies = null,
        array $serverIds = [],
        ?\App\Connections\Registry\ConnectionRunWatch $runWatch = null,
        array $jellyfinFolders = [],
        ?\App\Core\Files\FolderTimes $folderTimes = null,
        array $held = [],
        array $items = [],
        ?ConnectionRegistry $connectionRegistry = null,
    ): array {
        $config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($runOptions);
        $runOptions->method('isDryRun')->willReturn($dryRun);

        $gap = $gapSource ?? static fn(): int => 0;
        $config->method('settingInt')->willReturnCallback(
            static fn(string $key): int => $key === 'library.media_server_notify_gap_ms' ? $gap() : 0,
        );

        $libraries = $libraryRegistry;
        if ($libraries === null) {
            $libraries = self::createStub(LibraryRegistry::class);
            $libraries->method('findLibraryPathForPath')->willReturn($libraryPath ?? $this->libraryPath());
        }

        $baseUrl = $baseUrlSource ?? static fn(Connection $connection): string => 'http://' . $connection->id;
        $registry = $connectionRegistry;
        if ($registry === null) {
            $registry = self::createStub(ConnectionRegistry::class);
            $registry->method('getConnections')->willReturn($connections);
            $registry->method('getConnection')->willReturnCallback(
                static fn(?string $id): ?Connection => array_find($connections, static fn(Connection $connection): bool => $connection->id === $id),
            );
            $registry->method('buildConnectionBaseUrl')->willReturnCallback($baseUrl);
        }
        $serverKeys = self::createStub(ServerKeyReader::class);
        $serverKeys->method('current')->willReturnCallback(static fn(): ServerKeys => ServerKeys::group($connections, $baseUrl, $serverIds));

        $plex = $this->createMock(PlexApiClient::class);
        $jellyfin = $this->createMock(JellyfinFamilyApiClient::class);
        $sleeper = new RecordingSleeper();
        $listed = [];
        foreach ($jellyfinFolders === [] || is_array($jellyfinFolders[0]) ? $jellyfinFolders : [$jellyfinFolders] as $folders) {
            $listed[] = ['Name' => 'Media', 'Locations' => $folders];
        }
        $jellyfin->method('getLibraries')->willReturn(Result::successWithArray($listed));
        $jellyfinClient = new JellyfinFamilyNotifyClient(new \App\Connections\Jellyfin\Notify\JellyfinFamilyMediaUpdates($jellyfin, $this->spyLogger, new \Tests\Support\Clock\SettableMonotonicClock()), self::createStub(ResultHandler::class), $runWatch);
        $notifier = new MediaServerNotifier(
            $config,
            $runOptions,
            $libraries,
            $registry,
            new MediaServerNotifyClients([
                'plex' => new PlexNotifyClient(
                    $plex,
                    $plexIndex = new PlexSectionIndex($plex, self::createStub(ResultHandler::class), new \Tests\Support\Clock\SettableMonotonicClock()),
                    new \App\Connections\Plex\Services\PlexFolderRefresh($plex, $plexIndex, $this->spyLogger),
                    new \App\Connections\Plex\Notify\PlexTitleRefreshAfterMove($plex, $this->moveClock, $this->spyLogger, self::createStub(ResultHandler::class), function (int $microseconds): void {
                        $this->moveClock->advance($microseconds / 1_000_000);
                    }),
                    $this->spyLogger,
                    self::createStub(ResultHandler::class),
                ),
                'jellyfin' => $jellyfinClient,
                'emby' => $jellyfinClient,
            ]),
            new RequestPacer(
                $this->pacingDirectory,
                $this->spyLogger,
                $sleeper->now(...),
                $sleeper->sleep(...),
            ),
            $copies ?? self::createStub(MediaServerItemCopyRepository::class),
            $this->ledgers(),
            $this->spyLogger,
            self::createStub(ResultHandler::class),
            $serverKeys,
            $runWatch,
            $folderTimes ?? new \App\Core\Files\FolderTimes(),
            self::heldTitles($held, $items),
            $this->leftFolders,
        );

        return [$notifier, $plex, $jellyfin, $config, $sleeper];
    }

    /**
     * The titles every server held, and the IDs of their items, answered for the folders asked about.
     *
     * @param array<string, string> $held title folder => kind
     * @param array<string, list<string>> $items title folder => item IDs
     */
    private static function heldTitles(array $held, array $items = []): \App\MediaServer\Repositories\MediaServerTitleRepository
    {
        $titles = self::createStub(\App\MediaServer\Repositories\MediaServerTitleRepository::class);
        $titles->method('heldTitleKinds')->willReturnCallback(
            static fn(string $connection, array $folders): Result => Result::successWithArray(array_filter($held, static fn(string $folder): bool => in_array($folder, $folders, true), ARRAY_FILTER_USE_KEY)),
        );
        $titles->method('heldItemIds')->willReturnCallback(static function (string $connection, array $folders) use ($items): Result {
            $ids = [];
            foreach ($items as $folder => $held) {
                if (in_array($folder, $folders, true)) {
                    $ids = [...$ids, ...$held];
                }
            }

            return Result::successWithArray(array_values(array_unique($ids)));
        });

        return $titles;
    }

    public function testCreatedChangeFansOutWithMappedServerPaths(): void
    {
        [$notifier, $plex, $jellyfin] = $this->notifier([
            $this->connection('plex', 'plex'),
            $this->connection('jellyfin', 'jellyfin'),
        ]);
        $plex->expects(self::once())->method('getSections')->willReturn(Result::successWithArray([
            ['key' => '7', 'Location' => [['path' => '/srv/media']]],
        ]));
        $plex->expects(self::once())->method('refreshSectionPath')
            ->with('http://plex', 'token', '7', '/srv/media/Show')
            ->willReturn(Result::success());
        $jellyfin->expects(self::once())->method('notifyLibraryUpdates')->with(
            'http://jellyfin',
            'token',
            [['path' => '/srv/media/Show', 'type' => MediaServerUpdateType::Created]],
        )->willReturn(Result::success());

        $notifier->afterCopy(['C:/media/Show/episode.mkv']);
    }

    /**
     * Inside a run, a server that did not answer is told nothing more, one the connection monitor
     * holds is told nothing, and the run's message names both once.
     */
    public function testARunTellsAServerThatDidNotAnswerOrIsHeldNothingMoreAndNamesIt(): void
    {
        $connections = [$this->connection('plex', 'plex'), $this->connection('jellyfin', 'jellyfin')];
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getConnection')->willReturnCallback(static fn(string $id): ?Connection => array_find($connections, static fn(Connection $c): bool => $c->id === $id));
        $watch = new \App\Connections\Registry\ConnectionRunWatch(
            \Tests\Support\Connections\ConnectionReaches::with(
                self::createStub(\App\Connections\Registry\ConnectionHealthLedger::class),
                self::createStub(Config::class),
                ['plex' => new \App\Connections\Registry\ConnectionOutage('2026-12-10 19:58:00', 'Plex did not answer at plex:1; nothing is accepting connections there.')],
            ),
            $registry,
        );
        $watch->begin();
        [$notifier, $plex, $jellyfin] = $this->notifier($connections, runWatch: $watch);
        $plex->expects(self::never())->method('refreshSectionPath');
        $jellyfin->expects(self::once())->method('notifyLibraryUpdates')
            ->willReturn(Result::runtimeFailure('Failed to connect')->withFailureReason(\App\Connections\Registry\ConnectionFailure::Refused));

        $notifier->afterCopy(['C:/media/Show/episode.mkv']);
        $notifier->afterCopy(['C:/media/Other Show/episode.mkv']);

        self::assertSame(
            'Jellyfin and Plex could not be read, so they were not told about the changes. Nothing is accepting connections at jellyfin:1. '
            . UnbrokenTimes::in('Plex was left out because it has been unavailable since 2026-12-10 19:58:00. Plex did not answer at plex:1; nothing is accepting connections there.'),
            $watch->sentences(),
        );
    }

    public function testOneChangedPathRefreshesEveryPlexSectionContainingIt(): void
    {
        [$notifier, $plex, , , $sleeper] = $this->notifier(
            [$this->connection('plex', 'plex')],
            gapSource: static fn(): int => 1000,
        );
        $plex->expects(self::once())->method('getSections')->willReturn(Result::successWithArray([
            ['key' => '7', 'Location' => [['path' => '/srv/media/FOREIGN'], ['path' => '/srv/media']]],
            ['key' => '8', 'Location' => [['path' => '/srv/media/FOREIGN']]],
        ]));

        $requests = [];
        $plex->expects(self::exactly(2))->method('refreshSectionPath')
            ->willReturnCallback(static function (string $baseUrl, string $token, string $sectionKey, string $path) use (&$requests): Result {
                $requests[] = [$baseUrl, $token, $sectionKey, $path];
                return $sectionKey === '7' ? Result::runtimeFailure('offline') : Result::success();
            });

        $notifier->afterCopy(['C:/media/FOREIGN/Title/episode.mkv']);

        self::assertSame([
            ['http://plex', 'token', '7', '/srv/media/FOREIGN/Title'],
            ['http://plex', 'token', '8', '/srv/media/FOREIGN/Title'],
        ], $requests);
        self::assertSame([1_000_000], $sleeper->sleeps);
    }

    public function testPlexSkipsWhenNoSectionContainsTheMappedPath(): void
    {
        [$notifier, $plex, $jellyfin] = $this->notifier([$this->connection('plex', 'plex')]);
        $plex->method('getSections')->willReturn(Result::successWithArray([
            ['key' => '7', 'Location' => [['path' => '/different']]],
        ]));
        $plex->expects(self::never())->method('refreshSectionPath');
        $jellyfin->expects(self::never())->method('notifyLibraryUpdates');

        $notifier->afterCopy(['C:/media/Show/episode.mkv']);
    }

    public function testConnectionAndLibraryFlagsDisableNotification(): void
    {
        [$connectionOff, $plexA, $jellyfinA] = $this->notifier([
            $this->connection('jellyfin', 'jellyfin', false),
        ]);
        $plexA->expects(self::never())->method('refreshSectionPath');
        $jellyfinA->expects(self::never())->method('notifyLibraryUpdates');
        $connectionOff->afterCopy(['C:/media/Show/episode.mkv']);

        [$libraryOff, $plexB, $jellyfinB] = $this->notifier(
            [$this->connection('jellyfin', 'jellyfin')],
            $this->libraryPath([]),
        );
        $plexB->expects(self::never())->method('refreshSectionPath');
        $jellyfinB->expects(self::never())->method('notifyLibraryUpdates');
        $libraryOff->afterCopy(['C:/media/Show/episode.mkv']);
    }

    public function testARescanOnRequestIgnoresTheFileChangeSwitchAndNamesTheServersAsked(): void
    {
        [$notifier, , $jellyfin] = $this->notifier([
            $this->connection('jellyfin', 'jellyfin', false),
            $this->connection('sonarr', 'sonarr'),
        ]);
        $jellyfin->expects(self::once())->method('notifyLibraryUpdates')->with(
            'http://jellyfin',
            'token',
            [['path' => '/srv/media/Show', 'type' => MediaServerUpdateType::Modified]],
        )->willReturn(Result::success());

        self::assertSame(['Jellyfin'], $notifier->rescanOnRequest(['C:/media/Show/episode.mkv']));
    }

    public function testARescanOnRequestStillHonorsALibraryPathThatNamesNoServer(): void
    {
        [$notifier, , $jellyfin] = $this->notifier(
            [$this->connection('jellyfin', 'jellyfin', false)],
            $this->libraryPath([]),
        );
        $jellyfin->expects(self::never())->method('notifyLibraryUpdates');

        self::assertSame([], $notifier->rescanOnRequest(['C:/media/Show/episode.mkv']));
    }

    /**
     * A change in a work folder refreshes no media server. The work folder's entry names
     * every media server, so only its kind keeps the notification from going out.
     */
    public function testAChangeInAWorkFolderNotifiesNoMediaServer(): void
    {
        [$notifier, $plex, $jellyfin] = $this->notifier(
            [$this->connection('plex', 'plex'), $this->connection('jellyfin', 'jellyfin')],
            libraryRegistry: FixedLibraryRegistry::of([
                new Library('downloads', 'Downloads', '', [$this->libraryPath()], LibraryKind::WorkFolder),
            ]),
        );
        $plex->expects(self::never())->method('refreshSectionPath');
        $jellyfin->expects(self::never())->method('notifyLibraryUpdates');

        $notifier->afterCopy(['C:/media/Show/episode.mkv']);
    }

    public function testDryRunSendsNothing(): void
    {
        [$notifier, $plex, $jellyfin] = $this->notifier([
            $this->connection('jellyfin', 'jellyfin'),
        ], dryRun: true);
        $plex->expects(self::never())->method('refreshSectionPath');
        $jellyfin->expects(self::never())->method('notifyLibraryUpdates');

        $notifier->afterDelete(['C:/media/Show'], []);
    }

    public function testFailureOnOneConnectionDoesNotAbortTheNext(): void
    {
        [$notifier, $plex, $jellyfin] = $this->notifier([
            $this->connection('plex', 'plex'),
            $this->connection('jellyfin', 'jellyfin'),
        ]);
        $plex->method('getSections')->willReturn(Result::successWithArray([
            ['key' => '7', 'Location' => [['path' => '/srv/media']]],
        ]));
        $plex->method('refreshSectionPath')->willReturn(Result::runtimeFailure('offline'));
        $jellyfin->expects(self::once())->method('notifyLibraryUpdates')
            ->willReturn(Result::success());

        $notifier->afterCopy(['C:/media/Show/episode.mkv']);
    }

    public function testScanLedgerStormCapSkipsTheWholeBatch(): void
    {
        [$notifier, $plex, $jellyfin] = $this->notifier([
            $this->connection('jellyfin', 'jellyfin'),
        ], scanNotify: true);
        $plex->expects(self::never())->method('refreshSectionPath');
        $jellyfin->expects(self::never())->method('notifyLibraryUpdates');
        $paths = [];
        for ($i = 0; $i < 26; $i++) {
            $paths[] = 'C:/media/Show-' . $i;
        }

        $notifier->afterScanLedger($paths, 'manual');
    }

    public function testMovedTitleNotifiesBothFoldersOnlyForAllChanges(): void
    {
        $app = new Connection('app', 'App', 'jellyfin', true, 'host', 8096, false, '', 'key', '', scanRequests: \App\Connections\Registry\ScanRequests::App);
        [$notifier, $plex, $jellyfin] = $this->notifier([$this->connection('jellyfin', 'jellyfin'), $app]);
        $plex->expects(self::never())->method('refreshSectionPath');
        $jellyfin->expects(self::once())->method('notifyLibraryUpdates')->with('http://jellyfin', 'token', [
            ['path' => '/srv/media/New', 'type' => MediaServerUpdateType::Created],
            ['path' => '/srv/media/Old', 'type' => MediaServerUpdateType::Deleted],
        ])->willReturn(Result::success());
        $notifier->afterScanLedger(['C:/media/New', 'C:/media/New'], 'watch', ['C:/media/Old' => ['C:/media/New']]);
    }

    public function testMoveSourceFoldersCountTowardTheStormCap(): void
    {
        [$notifier, $plex, $jellyfin] = $this->notifier([$this->connection('jellyfin', 'jellyfin')]);
        $plex->expects(self::never())->method('refreshSectionPath');
        $jellyfin->expects(self::never())->method('notifyLibraryUpdates');
        $destinations = array_map(static fn(int $n): string => 'C:/media/New-' . $n, range(1, SettingsRegistry::MEDIA_SERVER_NOTIFY_STORM_CAP));
        $notifier->afterScanLedger($destinations, 'watch', ['C:/media/Old' => $destinations]);
    }

    public function testDryRunSendsNeitherMovedFolderNotification(): void
    {
        [$notifier, $plex, $jellyfin] = $this->notifier([$this->connection('jellyfin', 'jellyfin')], dryRun: true);
        $plex->expects(self::never())->method('refreshSectionPath');
        $jellyfin->expects(self::never())->method('notifyLibraryUpdates');
        $notifier->afterScanLedger(['C:/media/New'], 'manual', ['C:/media/Old' => ['C:/media/New']]);
    }

    public function testScanLedgerKeepsANowMissingTitleDirectoryAsTheNotifyScope(): void
    {
        [$notifier, $plex, $jellyfin] = $this->notifier([
            $this->connection('jellyfin', 'jellyfin'),
        ], scanNotify: true);
        $plex->expects(self::never())->method('refreshSectionPath');
        $jellyfin->expects(self::once())->method('notifyLibraryUpdates')->with(
            'http://jellyfin',
            'token',
            [['path' => '/srv/media/Missing Show', 'type' => MediaServerUpdateType::Created]],
        )->willReturn(Result::success());

        $notifier->afterScanLedger(['C:/media/Missing Show'], 'manual');
    }

    /**
     * The cap SKIPS the batch; it does not queue it. So the boundary decides between
     * "every one of these folders is refreshed" and "none of them are, ever", and the
     * only visible difference is a log line nobody reads.
     *
     * The existing storm test proves 26 is over the cap. This one proves 25 is not: with
     * `>=` in place of `>` the last honored batch size silently becomes 24.
     */
    public function testScanLedgerNotifiesABatchExactlyAtTheStormCap(): void
    {
        [$notifier, $plex, $jellyfin] = $this->notifier([
            $this->connection('jellyfin', 'jellyfin'),
        ], scanNotify: true);
        $paths = [];
        for ($i = 0; $i < SettingsRegistry::MEDIA_SERVER_NOTIFY_STORM_CAP; $i++) {
            $paths[] = 'C:/media/Show-' . $i;
        }
        $plex->expects(self::never())->method('refreshSectionPath');
        $jellyfin->expects(self::once())->method('notifyLibraryUpdates')
            ->with(
                'http://jellyfin',
                'token',
                self::callback(static fn(array $updates): bool => count($updates) === SettingsRegistry::MEDIA_SERVER_NOTIFY_STORM_CAP),
            )
            ->willReturn(Result::success());

        $notifier->afterScanLedger($paths, 'manual');
    }

    /**
     * A scan of a new library enters every title in the ledger, so grouping the ledger by
     * server takes time in proportion to its titles. Eight times the titles in far more than
     * eight times the time means the list is copied at every title, which took 37 seconds
     * for 80,000 titles.
     */
    public function testGroupingALongLedgerTakesTimeInProportionToItsTitles(): void
    {
        [$notifier, , $jellyfin] = $this->notifier([$this->connection('jellyfin', 'jellyfin')]);
        $jellyfin->expects(self::never())->method('notifyLibraryUpdates');
        $seconds = static function (int $count) use ($notifier): float {
            $titles = self::titles('Show', $count);
            $started = hrtime(true);
            $notifier->afterScanLedger($titles, 'manual');

            return (hrtime(true) - $started) / 1_000_000_000;
        };
        $seconds(500);

        $short = $seconds(10_000);
        $long = $seconds(80_000);

        self::assertLessThan(24, $long / $short, sprintf('10,000 titles took %.3f s and 80,000 titles took %.3f s.', $short, $long));
    }

    /**
     * The scan's notify against a slow, plain answer, over made-up libraries. Two Plex
     * connections share one server, as do two Jellyfin connections, and a third Plex and an
     * Emby stand alone. A server whose connections together have over 25 folders with changed
     * media is sent nothing. Otherwise each connection is sent its own folders with changed
     * media, and its NFO-only folders when its type reads them and the server has 25 or fewer.
     */
    public function testTheScanNotifyMatchesAPlainAnswerOverMadeUpLibraries(): void
    {
        $servers = ['p1' => 'http://plex-a:32400', 'p2' => 'http://PLEX-A:32400/', 'p3' => 'http://plex-b:32400', 'j1' => 'http://jf:8096', 'j2' => 'http://jf:8096', 'e1' => 'http://jf:8097'];
        $types = ['p1' => 'plex', 'p2' => 'plex', 'p3' => 'plex', 'j1' => 'jellyfin', 'j2' => 'jellyfin', 'e1' => 'emby'];
        mt_srand(20261127);
        for ($trial = 0; $trial < 150; $trial++) {
            $connections = [];
            $takesScans = [];
            foreach ($types as $id => $type) {
                $enabled = mt_rand(0, 9) > 0;
                $choice = [\App\Connections\Registry\ScanRequests::All, \App\Connections\Registry\ScanRequests::All, \App\Connections\Registry\ScanRequests::App][mt_rand(0, 2)];
                $connections[] = new Connection(id: $id, name: strtoupper($id), type: $type, enabled: $enabled, address: $id, port: 1, ssl: false, baseUrl: '', apiKey: $id, webUrl: '', pathMappings: [['remote' => '/srv/media', 'local' => 'C:/media']], scanRequests: $choice);
                $takesScans[$id] = $enabled && $choice === \App\Connections\Registry\ScanRequests::All;
            }
            $paths = [];
            $changed = [];
            $sidecarOnly = [];
            /** @var array<string, array<string, true>> $ownMedia by connection */
            $ownMedia = array_fill_keys(array_keys($types), []);
            /** @var array<string, array<string, true>> $ownSidecar by connection */
            $ownSidecar = array_fill_keys(array_keys($types), []);
            foreach (range(0, 3) as $root) {
                $ids = array_values(array_filter(array_keys($types), static fn(string $id): bool => mt_rand(0, 2) === 0));
                $paths[] = new LibraryPath('C:/media/r' . $root, 'series', $root + 1, null, false, $ids);
                foreach (range(1, mt_rand(1, 22)) as $n) {
                    $folder = 'C:/media/r' . $root . '/Show-' . $n;
                    $isSidecarOnly = mt_rand(0, 2) === 0;
                    $changed[] = $folder;
                    if ($isSidecarOnly) {
                        $sidecarOnly[] = $folder;
                    }
                    foreach ($ids as $id) {
                        if ($takesScans[$id] && $isSidecarOnly) {
                            $ownSidecar[$id][str_replace('C:/media', '/srv/media', $folder)] = true;
                        } elseif ($takesScans[$id]) {
                            $ownMedia[$id][str_replace('C:/media', '/srv/media', $folder)] = true;
                        }
                    }
                }
            }
            $expected = [];
            foreach (array_keys($types) as $id) {
                $media = [];
                $sidecar = [];
                foreach (array_keys($types) as $other) {
                    if (strtolower(rtrim($servers[$other], '/')) === strtolower(rtrim($servers[$id], '/'))) {
                        $media += $ownMedia[$other];
                        $sidecar += $types[$other] === 'plex' ? [] : $ownSidecar[$other];
                    }
                }
                $sent = count($media) > SettingsRegistry::MEDIA_SERVER_NOTIFY_STORM_CAP ? [] : $ownMedia[$id];
                if (count($media) <= SettingsRegistry::MEDIA_SERVER_NOTIFY_STORM_CAP && $types[$id] !== 'plex' && count($sidecar) <= SettingsRegistry::MEDIA_SERVER_NOTIFY_STORM_CAP) {
                    $sent += $ownSidecar[$id];
                }
                // Two Plex connections to one server ask it once for each folder, as a run does.
                $as = $types[$id] === 'plex' ? 'plex ' . strtolower(rtrim($servers[$id], '/')) : $id;
                if ($sent !== []) {
                    $expected[$as] = array_values(array_unique([...$expected[$as] ?? [], ...array_keys($sent)]));
                    sort($expected[$as]);
                }
            }

            [$notifier, $plex, $jellyfin] = $this->notifier(
                $connections,
                baseUrlSource: static fn(Connection $connection): string => $servers[$connection->id],
                libraryRegistry: FixedLibraryRegistry::withPaths($paths),
            );
            $actual = [];
            $plex->method('getSections')->willReturn(Result::successWithArray([['key' => '1', 'Location' => [['path' => '/srv/media']]]]));
            $plex->method('refreshSectionPath')->willReturnCallback(static function (string $baseUrl, string $token, string $sectionKey, string $path) use (&$actual): Result {
                $actual['plex ' . strtolower(rtrim($baseUrl, '/'))][] = $path;

                return Result::success();
            });
            $jellyfin->method('notifyLibraryUpdates')->willReturnCallback(static function (string $baseUrl, string $token, array $updates) use (&$actual): Result {
                $actual[$token] = [...$actual[$token] ?? [], ...array_column($updates, 'path')];

                return Result::success();
            });
            shuffle($changed);

            $notifier->afterScanLedger($changed, 'manual', [], $sidecarOnly);

            array_walk($actual, static function (array &$sent): void {
                sort($sent);
            });
            ksort($actual);
            ksort($expected);
            self::assertSame($expected, $actual, 'Trial ' . $trial);
        }
    }

    /** @return list<string> */
    private static function titles(string $name, int $count, string $root = 'C:/media'): array
    {
        return array_map(static fn(int $n): string => $root . '/' . $name . '-' . $n, range(1, $count));
    }

    /**
     * Twenty series whose only change is NFO files and six with a new episode: the NFO titles
     * take no room under the cap, so Jellyfin hears of all 26. Plex hears of the six, because
     * a Plex scan reads no NFO file or image.
     */
    public function testTitlesWithOnlyChangedSidecarsTakeNoRoomUnderTheCap(): void
    {
        [$notifier, $plex, $jellyfin] = $this->notifier([$this->connection('plex', 'plex'), $this->connection('jellyfin', 'jellyfin')]);
        $sidecarOnly = self::titles('Nfo', 20);
        $media = self::titles('Episode', 6);
        $plexSent = $this->plexSections($plex, ['7' => ['/srv/media']]);
        $jellyfinPaths = [];
        $jellyfin->expects(self::once())->method('notifyLibraryUpdates')
            ->willReturnCallback(static function (string $baseUrl, string $token, array $updates) use (&$jellyfinPaths): Result {
                $jellyfinPaths = array_column($updates, 'path');
                return Result::success();
            });

        $notifier->afterScanLedger([...$sidecarOnly, ...$media], 'manual', [], $sidecarOnly);

        self::assertSame(str_replace('C:/media', '/srv/media', $media), array_column($plexSent->getArrayCopy(), 1));
        self::assertSame(str_replace('C:/media', '/srv/media', [...$sidecarOnly, ...$media]), $jellyfinPaths);
    }

    /**
     * Plex is asked about the folder with a new episode and not the three with only a new NFO
     * file, and the line says a Plex scan reads neither, while Jellyfin is asked about all four.
     */
    public function testPlexIsNotAskedAboutFoldersWithOnlyChangedNfoFilesOrImages(): void
    {
        [$notifier, $plex, $jellyfin] = $this->notifier([$this->connection('plex', 'plex'), $this->connection('jellyfin', 'jellyfin')]);
        $sidecarOnly = self::titles('Nfo', 3);
        $plexSent = $this->plexSections($plex, ['7' => ['/srv/media']]);
        $jellyfin->expects(self::once())->method('notifyLibraryUpdates')
            ->with('http://jellyfin', 'token', self::callback(static fn(array $updates): bool => count($updates) === 4))
            ->willReturn(Result::success());

        $notifier->afterScanLedger([...$sidecarOnly, 'C:/media/Episode-1'], 'manual', [], $sidecarOnly);

        self::assertSame([['7', '/srv/media/Episode-1']], $plexSent->getArrayCopy());
        self::assertSame([], $this->spyLogger->messagesAt(LogLevel::Info));
        self::assertSame(
            ['Plex was asked about the 1 folder with changed media files and not the 3 with only changed NFO files or images, which a Plex scan does not read.'],
            $this->spyLogger->messagesAt(LogLevel::Verbose),
        );
    }

    /** A Plex connection whose every folder changed only NFO files or images is sent nothing, and its line says why. */
    public function testPlexWithOnlyNfoFoldersIsNotAskedAndTheLineSaysWhy(): void
    {
        [$notifier, $plex] = $this->notifier([$this->connection('plex', 'plex')]);
        $sidecarOnly = self::titles('Nfo', 3);
        $plex->expects(self::never())->method('getSections');
        $plex->expects(self::never())->method('refreshSectionPath');

        $notifier->afterScanLedger($sidecarOnly, 'manual', [], $sidecarOnly);

        self::assertSame(
            ['Plex was not asked to scan, because the scan changed only NFO files or images in 3 of its folders, which a Plex scan does not read.'],
            $this->spyLogger->messagesAt(LogLevel::Info),
        );
    }

    /**
     * Two connections to one Plex, one for each library root, share one cap, because the
     * server takes every request either sends. Fifteen titles on each is 30 for the server.
     */
    public function testTwoConnectionsToOneServerShareOneCap(): void
    {
        $tv = new LibraryPath('C:/media/tv', 'series', 1, null, false, ['shows']);
        $kids = new LibraryPath('C:/media/kids', 'series', 1, null, false, ['movies']);
        [$notifier, $plex] = $this->notifier(
            [$this->connection('shows', 'plex'), $this->connection('movies', 'plex')],
            baseUrlSource: static fn(Connection $connection): string => 'http://one-plex:32400',
            libraryRegistry: FixedLibraryRegistry::withPaths([$tv, $kids]),
        );
        $plex->expects(self::never())->method('refreshSectionPath');

        $notifier->afterScanLedger([...self::titles('Show', 15, 'C:/media/tv'), ...self::titles('Kid', 15, 'C:/media/kids')], 'manual');

        self::assertSame(
            ['Shows and Movies were not asked to scan, because the scan changed media files in 30 folders of the server they share and the notify cap is 25. Bulk discovery is left to its own scanner.'],
            $this->spyLogger->messagesAt(LogLevel::Info),
        );
    }

    /** The cap of the NFO-only folders is the server's too, so two Jellyfin connections to one server share it. */
    public function testTwoConnectionsToOneServerShareTheCapOfNfoOnlyFolders(): void
    {
        $tv = new LibraryPath('C:/media/tv', 'series', 1, null, false, ['jellyfin']);
        $kids = new LibraryPath('C:/media/kids', 'series', 1, null, false, ['emby']);
        [$notifier, , $jellyfin] = $this->notifier(
            [$this->connection('jellyfin', 'jellyfin'), $this->connection('emby', 'jellyfin')],
            baseUrlSource: static fn(Connection $connection): string => 'http://one-jellyfin:8096',
            libraryRegistry: FixedLibraryRegistry::withPaths([$tv, $kids]),
        );
        $sidecarOnly = [...self::titles('Nfo', 15, 'C:/media/tv'), ...self::titles('Nfo', 15, 'C:/media/kids')];
        $jellyfin->expects(self::once())->method('notifyLibraryUpdates')
            ->with('http://one-jellyfin:8096', 'token', [['path' => '/srv/media/tv/Episode-1', 'type' => MediaServerUpdateType::Created]])
            ->willReturn(Result::success());

        $notifier->afterScanLedger([...$sidecarOnly, 'C:/media/tv/Episode-1'], 'manual', [], $sidecarOnly);

        self::assertSame(
            ['Jellyfin was asked about the 1 folder with changed media files and not the 30 with only changed NFO files or images, because those pass the notify cap of 25.'],
            $this->spyLogger->messagesAt(LogLevel::Verbose),
        );
        self::assertSame(
            ['Emby was not asked to scan, because the scan changed only NFO files or images in its folders, and the server it shares with Jellyfin has 30 such folders, which is over the notify cap for those of 25. They are left to its own scanner.'],
            $this->spyLogger->messagesAt(LogLevel::Info),
        );
    }

    /**
     * Each connection counts the titles of its own library paths. One with 26 titles of
     * changed media is sent nothing, and its log line names it, while one with three is sent
     * its three.
     */
    public function testAConnectionOverTheCapIsSentNothingWhileAnotherUnderItIsSentItsTitles(): void
    {
        $tv = new LibraryPath('C:/media/tv', 'series', 1, null, false, ['jellyfin']);
        $films = new LibraryPath('C:/media/films', 'movies', 2, null, false, ['emby']);
        [$notifier, , $jellyfin] = $this->notifier(
            [$this->connection('jellyfin', 'jellyfin'), $this->connection('emby', 'emby')],
            libraryRegistry: FixedLibraryRegistry::withPaths([$tv, $films]),
        );
        $shows = self::titles('Show', SettingsRegistry::MEDIA_SERVER_NOTIFY_STORM_CAP + 1, 'C:/media/tv');
        $movies = self::titles('Movie', 3, 'C:/media/films');
        $sent = [];
        $jellyfin->expects(self::once())->method('notifyLibraryUpdates')
            ->willReturnCallback(static function (string $baseUrl, string $token, array $updates) use (&$sent): Result {
                $sent[$baseUrl] = array_column($updates, 'path');
                return Result::success();
            });

        $notifier->afterScanLedger([...$shows, ...$movies, 'C:/media/tv/Nfo-1'], 'manual', [], ['C:/media/tv/Nfo-1']);

        self::assertSame(['http://emby' => str_replace('C:/media', '/srv/media', $movies)], $sent);
        self::assertCount(1, $this->spyLogger->messagesAt(LogLevel::Info));
        self::assertStringContainsString('Jellyfin', $this->spyLogger->messagesAt(LogLevel::Info)[0]);
    }

    /** Fifteen titles on each of two connections is 30 in the scan and 15 under each cap. */
    public function testTheCapCountsEachConnectionsOwnTitles(): void
    {
        $tv = new LibraryPath('C:/media/tv', 'series', 1, null, false, ['jellyfin']);
        $films = new LibraryPath('C:/media/films', 'movies', 2, null, false, ['emby']);
        [$notifier, , $jellyfin] = $this->notifier(
            [$this->connection('jellyfin', 'jellyfin'), $this->connection('emby', 'emby')],
            libraryRegistry: FixedLibraryRegistry::withPaths([$tv, $films]),
        );
        $shows = self::titles('Show', 15, 'C:/media/tv');
        $movies = self::titles('Movie', 15, 'C:/media/films');
        $sent = [];
        $jellyfin->expects(self::exactly(2))->method('notifyLibraryUpdates')
            ->willReturnCallback(static function (string $baseUrl, string $token, array $updates) use (&$sent): Result {
                $sent[$baseUrl] = array_column($updates, 'path');
                return Result::success();
            });

        $notifier->afterScanLedger([...$shows, ...$movies], 'manual');

        self::assertSame([
            'http://jellyfin' => str_replace('C:/media', '/srv/media', $shows),
            'http://emby' => str_replace('C:/media', '/srv/media', $movies),
        ], $sent);
    }

    /**
     * Titles with only changed sidecars past the cap of their own are left out, so a scan that
     * found NFO files beside every series asks no server about each of them, and the titles
     * with changed media are still sent.
     */
    public function testSidecarOnlyTitlesPastTheCapAreLeftOutAndTheMediaTitlesAreSent(): void
    {
        [$notifier, , $jellyfin] = $this->notifier([$this->connection('jellyfin', 'jellyfin')]);
        $sidecarOnly = self::titles('Nfo', SettingsRegistry::MEDIA_SERVER_NOTIFY_STORM_CAP + 1);
        $media = self::titles('Episode', 2);
        $jellyfin->expects(self::once())->method('notifyLibraryUpdates')
            ->with('http://jellyfin', 'token', [
                ['path' => '/srv/media/Episode-1', 'type' => MediaServerUpdateType::Created],
                ['path' => '/srv/media/Episode-2', 'type' => MediaServerUpdateType::Created],
            ])
            ->willReturn(Result::success());

        $notifier->afterScanLedger([...$sidecarOnly, ...$media], 'manual', [], $sidecarOnly);

        self::assertCount(1, $this->spyLogger->messagesAt(LogLevel::Verbose));
    }

    /** A folder that a media file left is a change of media, so it takes room under the cap. */
    public function testAMoveSourceFolderCountsAsChangedMedia(): void
    {
        [$notifier, , $jellyfin] = $this->notifier([$this->connection('jellyfin', 'jellyfin')]);
        $destinations = self::titles('New', SettingsRegistry::MEDIA_SERVER_NOTIFY_STORM_CAP);
        $jellyfin->expects(self::never())->method('notifyLibraryUpdates');

        $notifier->afterScanLedger($destinations, 'watch', ['C:/media/Old' => $destinations]);
    }

    /**
     * A folder that only NFO files or images left is NFO-only, as the folder they arrived in is,
     * so it takes no room under the cap of folders with changed media and is sent with the rest.
     */
    public function testAFolderThatOnlyNfoFilesLeftTakesNoRoomUnderTheCap(): void
    {
        [$notifier, , $jellyfin] = $this->notifier([$this->connection('jellyfin', 'jellyfin')]);
        $destinations = self::titles('New', SettingsRegistry::MEDIA_SERVER_NOTIFY_STORM_CAP);
        $paths = [];
        $types = [];
        $jellyfin->expects(self::once())->method('notifyLibraryUpdates')
            ->willReturnCallback(static function (string $baseUrl, string $token, array $updates) use (&$paths, &$types): Result {
                $paths = array_column($updates, 'path');
                $types = array_column($updates, 'type');
                return Result::success();
            });

        $notifier->afterScanLedger($destinations, 'watch', ['C:/media/Old' => ['C:/media/New-1']], ['C:/media/Old']);

        self::assertSame([...str_replace('C:/media', '/srv/media', $destinations), '/srv/media/Old'], $paths);
        self::assertSame(MediaServerUpdateType::Deleted, $types[SettingsRegistry::MEDIA_SERVER_NOTIFY_STORM_CAP] ?? null);
    }

    /**
     * An NFO file that moved to a folder in another Plex library leaves both folders NFO-only,
     * and a Plex scan reads neither, so Plex is not asked about the folder it left.
     */
    public function testPlexIsNotAskedAboutAFolderThatOnlyAnNfoFileLeft(): void
    {
        [$notifier, $plex] = $this->notifier([$this->connection('plex', 'plex')]);
        $plex->method('getSections')->willReturn(Result::successWithArray([
            ['key' => '7', 'Location' => [['path' => '/srv/media/tv']]],
            ['key' => '8', 'Location' => [['path' => '/srv/media/kids']]],
        ]));
        $plex->expects(self::never())->method('refreshSectionPath');
        $plex->expects(self::never())->method('refreshSection');

        $notifier->afterScanLedger(['C:/media/kids/Show'], 'manual', ['C:/media/tv/Show' => ['C:/media/kids/Show']], ['C:/media/kids/Show', 'C:/media/tv/Show']);

        self::assertSame(
            ['Plex was not asked to scan, because the scan changed only NFO files or images in 2 of its folders, which a Plex scan does not read.'],
            $this->spyLogger->messagesAt(LogLevel::Info),
        );
    }

    /**
     * A folder that a video left is changed media for Plex even when the ledger also lists it as
     * NFO-only under another spelling, because the folder is NFO-only only when every spelling is.
     */
    public function testAMoveSourceUnderASpellingWithMediaIsNotNfoOnly(): void
    {
        [$notifier, , $jellyfin] = $this->notifier([$this->connection('jellyfin', 'jellyfin')]);
        $destinations = self::titles('New', SettingsRegistry::MEDIA_SERVER_NOTIFY_STORM_CAP);
        $jellyfin->expects(self::never())->method('notifyLibraryUpdates');

        $notifier->afterScanLedger($destinations, 'watch', ['C:/media/Old' => ['C:/media/New-1'], 'C:\\media\\Old' => ['C:/media/New-2']], ['C:/media/Old']);
    }

    /**
     * One Jellyfin added once with HTTPS and once without answers one id, so it is one server
     * with one cap. Fifteen titles on each connection is 30 for the server, and neither is asked.
     */
    public function testOneServerUnderTwoAddressesHasOneCap(): void
    {
        $tv = new LibraryPath('C:/media/tv', 'series', 1, null, false, ['jellyfin']);
        $kids = new LibraryPath('C:/media/kids', 'series', 1, null, false, ['emby']);
        [$notifier, , $jellyfin] = $this->notifier(
            [$this->connection('jellyfin', 'jellyfin'), $this->connection('emby', 'jellyfin')],
            baseUrlSource: static fn(Connection $connection): string => $connection->id === 'jellyfin' ? 'http://10.0.0.5:8096' : 'https://10.0.0.5:8920',
            libraryRegistry: FixedLibraryRegistry::withPaths([$tv, $kids]),
            serverIds: ['jellyfin' => 'f00d', 'emby' => 'f00d'],
        );
        $jellyfin->expects(self::never())->method('notifyLibraryUpdates');

        $notifier->afterScanLedger([...self::titles('Show', 15, 'C:/media/tv'), ...self::titles('Kid', 15, 'C:/media/kids')], 'manual');

        self::assertSame(
            ['Jellyfin and Emby were not asked to scan, because the scan changed media files in 30 folders of the server they share and the notify cap is 25. Bulk discovery is left to its own scanner.'],
            $this->spyLogger->messagesAt(LogLevel::Info),
        );
    }

    /**
     * A Plex added by its IP address and by its plex.direct name, and a third connection to it
     * whose id is not recorded yet, are one server, which is named as the one they share.
     */
    public function testAPlexUnderItsIpAddressAndItsPlexDirectNameHasOneCap(): void
    {
        $paths = [];
        foreach (['shows', 'movies', 'server'] as $i => $id) {
            $paths[] = new LibraryPath('C:/media/' . $id, 'series', $i + 1, null, false, [$id]);
        }
        [$notifier, $plex] = $this->notifier(
            [$this->connection('shows', 'plex'), $this->connection('movies', 'plex'), $this->connection('server', 'plex')],
            baseUrlSource: static fn(Connection $connection): string => $connection->id === 'movies' ? 'https://192-168-1-10.abc123.plex.direct:32400' : 'http://192.168.1.10:32400',
            libraryRegistry: FixedLibraryRegistry::withPaths($paths),
            serverIds: ['shows' => 'abc123', 'movies' => 'abc123'],
        );
        $plex->expects(self::never())->method('refreshSectionPath');

        $notifier->afterScanLedger([...self::titles('Show', 10, 'C:/media/shows'), ...self::titles('Movie', 10, 'C:/media/movies'), ...self::titles('Other', 10, 'C:/media/server')], 'manual');

        self::assertSame(
            ['Shows, Movies, and Server were not asked to scan, because the scan changed media files in 30 folders of the server they share and the notify cap is 25. Bulk discovery is left to its own scanner.'],
            $this->spyLogger->messagesAt(LogLevel::Info),
        );
    }

    /** Two servers on one host with different ports stay two, with or without recorded ids. */
    public function testTwoServersOnOneHostWithDifferentPortsHaveACapEach(): void
    {
        foreach ([[], ['jellyfin' => 'f00d', 'emby' => 'beef']] as $serverIds) {
            $tv = new LibraryPath('C:/media/tv', 'series', 1, null, false, ['jellyfin']);
            $kids = new LibraryPath('C:/media/kids', 'series', 1, null, false, ['emby']);
            [$notifier, , $jellyfin] = $this->notifier(
                [$this->connection('jellyfin', 'jellyfin'), $this->connection('emby', 'jellyfin')],
                baseUrlSource: static fn(Connection $connection): string => $connection->id === 'jellyfin' ? 'http://nas:8096' : 'http://nas:8097',
                libraryRegistry: FixedLibraryRegistry::withPaths([$tv, $kids]),
                serverIds: $serverIds,
            );
            $sent = [];
            $jellyfin->expects(self::exactly(2))->method('notifyLibraryUpdates')
                ->willReturnCallback(static function (string $baseUrl, string $token, array $updates) use (&$sent): Result {
                    $sent[$baseUrl] = count($updates);
                    return Result::success();
                });

            $notifier->afterScanLedger([...self::titles('Show', 15, 'C:/media/tv'), ...self::titles('Kid', 15, 'C:/media/kids')], 'manual');

            self::assertSame(['http://nas:8096' => 15, 'http://nas:8097' => 15], $sent);
        }
    }

    /** The gap between requests is held for the server, so its two addresses wait for each other. */
    public function testTheGapIsHeldAcrossTwoAddressesOfOneServer(): void
    {
        [$notifier, , $jellyfin, , $sleeper] = $this->notifier(
            [$this->connection('jellyfin', 'jellyfin'), $this->connection('emby', 'jellyfin')],
            gapSource: static fn(): int => 1000,
            baseUrlSource: static fn(Connection $connection): string => $connection->id === 'jellyfin' ? 'http://10.0.0.5:8096' : 'https://jellyfin.example.com',
            serverIds: ['jellyfin' => 'f00d', 'emby' => 'f00d'],
        );
        $jellyfin->expects(self::exactly(2))->method('notifyLibraryUpdates')->willReturn(Result::success());

        $notifier->afterCopy(['C:/media/Show/episode.mkv']);

        self::assertSame([1_000_000], $sleeper->sleeps);
    }

    /**
     * The ledger may hold one folder under two spellings, one for its new episode and one for
     * its NFO file. The folder has changed media, so it is sent while the NFO-only folders
     * past their cap are left out.
     */
    public function testAFolderWithChangedMediaUnderAnySpellingIsNotSidecarOnly(): void
    {
        [$notifier, , $jellyfin] = $this->notifier([$this->connection('jellyfin', 'jellyfin')]);
        $sidecarOnly = self::titles('Nfo', SettingsRegistry::MEDIA_SERVER_NOTIFY_STORM_CAP + 1);
        $jellyfin->expects(self::once())->method('notifyLibraryUpdates')
            ->with('http://jellyfin', 'token', [['path' => '/srv/media/Episode-1', 'type' => MediaServerUpdateType::Created]])
            ->willReturn(Result::success());

        $notifier->afterScanLedger([...$sidecarOnly, 'C:/media/Episode-1', 'C:\\media\\Episode-1'], 'manual', [], [...$sidecarOnly, 'C:\\media\\Episode-1']);
    }

    /**
     * A connection whose every folder changed only NFO files or images, past their cap, is
     * sent nothing, and the line says it was not asked rather than that it was.
     */
    public function testAConnectionWithOnlySidecarFoldersPastTheirCapIsToldItWasNotAsked(): void
    {
        [$notifier, , $jellyfin] = $this->notifier([$this->connection('jellyfin', 'jellyfin')]);
        $sidecarOnly = self::titles('Nfo', SettingsRegistry::MEDIA_SERVER_NOTIFY_STORM_CAP + 1);
        $jellyfin->expects(self::never())->method('notifyLibraryUpdates');

        $notifier->afterScanLedger($sidecarOnly, 'manual', [], $sidecarOnly);

        self::assertSame([], $this->spyLogger->messagesAt(LogLevel::Verbose));
        $info = $this->spyLogger->messagesAt(LogLevel::Info);
        self::assertCount(1, $info);
        self::assertStringContainsString('Jellyfin was not asked to scan', $info[0]);
        self::assertStringContainsString('only NFO files or images in 26 of its folders', $info[0]);
    }

    /** One folder past the cap is named in the singular. */
    public function testTheSidecarLineCountsOneFolderInTheSingular(): void
    {
        [$notifier, , $jellyfin] = $this->notifier([$this->connection('jellyfin', 'jellyfin')]);
        $sidecarOnly = self::titles('Nfo', SettingsRegistry::MEDIA_SERVER_NOTIFY_STORM_CAP + 1);
        $jellyfin->method('notifyLibraryUpdates')->willReturn(Result::success());

        $notifier->afterScanLedger([...$sidecarOnly, 'C:/media/Episode-1'], 'manual', [], $sidecarOnly);

        $verbose = $this->spyLogger->messagesAt(LogLevel::Verbose);
        self::assertCount(1, $verbose);
        self::assertStringContainsString('the 1 folder with changed media files', $verbose[0]);
    }

    /**
     * @param array<string, list<string>> $copies
     */
    private function copies(array $copies): MediaServerItemCopyRepository
    {
        $repository = self::createStub(MediaServerItemCopyRepository::class);
        $repository->method('copiesOf')->willReturnCallback(
            static fn(array $paths): Result => Result::successWithArray(array_filter(
                $copies,
                static fn(string $path): bool => in_array($path, $paths, true),
                ARRAY_FILTER_USE_KEY,
            )),
        );

        return $repository;
    }

    /**
     * @param array<string, list<string>> $copies
     * @param list<array{string, string|null}> $sent
     */
    private function plexNotifier(array $copies, array &$sent, bool $isStopped = false): MediaServerNotifier
    {
        [$notifier, $plex] = $this->notifier([$this->connection('plex', 'plex')], copies: $this->copies($copies));
        $plex->method('getSections')->willReturn(Result::successWithArray([
            ['key' => '7', 'Location' => [['path' => '/srv/media/A'], ['path' => '/srv/media/B']]],
        ]));
        $plex->method('refreshSectionPath')->willReturnCallback(static function (string $baseUrl, string $token, string $sectionKey, string $path) use (&$sent, $isStopped): Result {
            if ($isStopped) {
                (new \Tests\Support\ThrowingOperation())();
            }
            $sent[] = [$sectionKey, $path];
            return Result::success();
        });
        $plex->method('refreshSection')->willReturnCallback(static function (string $baseUrl, string $token, string $sectionKey) use (&$sent): Result {
            $sent[] = [$sectionKey, null];
            return Result::success();
        });

        return $notifier;
    }

    /** Two titles of one run whose folders went ask for one scan of the library, after the last of them. */
    public function testARunAsksOnceForTheWholePlexLibraryThatHoldsCopiesOfWhatItDeleted(): void
    {
        $sent = [];
        $notifier = $this->plexNotifier([
            'C:/media/A/One/one.mkv' => ['C:/media/B/One/one.mkv'],
            'C:/media/A/Two/Season 01/e1.mkv' => ['C:/media/B/Two/Season 01/e1.mkv'],
        ], $sent);

        $notifier->beginRun();
        $notifier->afterDelete(['C:/media/A/One'], ['C:/media/A/One/one.mkv']);
        $notifier->afterDelete(['C:/media/A/Two/Season 01', 'C:/media/A/Two'], ['C:/media/A/Two/Season 01/e1.mkv']);
        $notifier->afterDelete(['C:/media/A/Alone'], ['C:/media/A/Alone/alone.mkv']);
        self::assertSame([['7', '/srv/media/A/Alone']], $sent);
        self::assertSame('C:/media/A/One', $notifier->pathOwedAtRunEnd());

        $notifier->endRun();
        self::assertSame([['7', '/srv/media/A/Alone'], ['7', null]], $sent);
        self::assertNull($notifier->pathOwedAtRunEnd());

        $notifier->beginRun();
        $notifier->endRun();
        self::assertCount(2, $sent);
    }

    /**
     * The ledgers stopped runs left, which count as settled.
     *
     * @return list<string>
     */
    private function ledgerFiles(): array
    {
        $files = glob($this->pacingDirectory . '-owed/*') ?: [];
        foreach ($files as $file) {
            touch($file, time() - 60);
        }

        return $files;
    }

    /** What another process sends for every run that was stopped. */
    private function sendWhatStoppedRunsOwed(MediaServerNotifier $notifier): void
    {
        $this->ledgerFiles();
        $config = self::createStub(Config::class);
        $duty = new \App\MediaServer\Notify\OwedScanDuty(
            $this->ledgers(),
            $notifier,
            new RequestPacer($this->pacingDirectory, $this->spyLogger),
            $config,
            new \Tests\Support\Clock\SettableMonotonicClock(),
            $this->spyLogger,
            self::createStub(\App\MediaManager\MediaManagerChangeSink::class),
            \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
        );
        for ($pass = 0; $pass < 5; $pass++) {
            self::assertFalse($duty->tick()->isFailure());
        }
    }

    /** A canceled run ends with its process, so what it held is sent from outside it, once. */
    public function testWhatACanceledRunHeldIsSentFromOutsideItOnce(): void
    {
        $sent = [];
        $copies = ['C:/media/A/One/one.mkv' => ['C:/media/B/One/one.mkv']];
        $canceled = $this->plexNotifier($copies, $sent);
        $canceled->beginRun();
        $canceled->removingFile('C:/media/A/One/one.mkv');
        $canceled->afterDelete(['C:/media/A/One'], ['C:/media/A/One/one.mkv']);
        $canceled->removingFile('C:/media/A/Two/two.mkv');
        self::assertSame([], $sent);
        unset($canceled);

        $this->sendWhatStoppedRunsOwed($this->plexNotifier($copies, $sent));
        self::assertSame([['7', '/srv/media/A/Two'], ['7', null]], $sent);
        self::assertSame([], $this->ledgerFiles());

        $this->sendWhatStoppedRunsOwed($this->plexNotifier($copies, $sent));
        self::assertCount(2, $sent);
    }

    /**
     * A run that asks connections to rescan and is stopped after it moved a title, before it asked
     * about it, has each server sent once the library scans the finished run would have sent for the
     * title folders the files left and went to, and never a metadata refresh.
     */
    public function testATitleAStoppedRunMovedIsSentWhatTheFinishedRunSends(): void
    {
        $changes = [
            ['kind' => 'file', 'oldPath' => 'C:/media/A/One/S1/e1.mkv', 'newPath' => 'C:/media/B/One/S1/e1.mkv'],
            ['kind' => 'file', 'oldPath' => 'C:/media/A/One/S1/e2.mkv', 'newPath' => 'C:/media/B/One/S1/e2.mkv'],
        ];
        $finished = [];
        $run = $this->plexNotifier([], $finished);
        $run->beginRun();
        $run->runAsksConnections(true);
        foreach ($changes as $change) {
            $run->movingFiles($change['oldPath'], $change['newPath'], false, false);
        }
        $run->afterMoveOrRename($changes, true);
        $run->endRun();
        self::assertNotSame([], $finished);

        $sent = [];
        $canceled = $this->plexNotifier([], $sent);
        $canceled->beginRun();
        $canceled->runAsksConnections(true);
        foreach ($changes as $change) {
            $canceled->movingFiles($change['oldPath'], $change['newPath'], false, false);
        }
        self::assertSame([], $sent);
        unset($canceled);

        $this->sendWhatStoppedRunsOwed($this->plexNotifier([], $sent));
        self::assertSame($finished, $sent);
        self::assertSame([], $this->ledgerFiles());

        $this->sendWhatStoppedRunsOwed($this->plexNotifier([], $sent));
        self::assertSame($finished, $sent);
    }

    /**
     * A run that changes files in place and is stopped before it asked about a title, as one stopped between
     * two seasons of a series is, has each server sent the library scan of that title folder that the run
     * sends for a change in place, and never a metadata refresh. A title the run asked about before the stop
     * is not sent again, and a run that asks no connection writes nothing down.
     */
    public function testATitleAStoppedRunChangedInPlaceIsSentWhatTheRunSendsForIt(): void
    {
        $finished = [];
        $run = $this->plexNotifier([], $finished);
        $run->beginRun();
        $run->runAsksConnections(true);
        $run->changingInPlace('C:/media/A/One/S01/e1.mkv');
        $run->afterInPlaceChange(['C:/media/A/One/S01/e1.mkv']);
        $run->endRun();
        self::assertNotSame([], $finished);

        $sent = [];
        $stopped = $this->plexNotifier([], $sent);
        $stopped->beginRun();
        $stopped->runAsksConnections(true);
        $stopped->changingInPlace('C:/media/A/Two/S01/e1.mkv');
        $stopped->afterInPlaceChange(['C:/media/A/Two/S01/e1.mkv']);
        $told = $sent;
        $stopped->changingInPlace('C:/media/A/One/S01/e1.mkv');
        $stopped->changingInPlace('C:/media/A/One/S01/e2.mkv');
        unset($stopped);
        self::assertCount(1, $told, 'the title asked about before the stop');

        $this->sendWhatStoppedRunsOwed($this->plexNotifier([], $sent));
        self::assertSame([...$told, ...$finished], $sent, 'the title left unfinished gets what the finished run sends for it, once');
        self::assertSame([], $this->ledgerFiles());

        $off = $this->plexNotifier([], $sent);
        $off->beginRun();
        $off->runAsksConnections(false);
        $off->changingInPlace('C:/media/A/One/S01/e1.mkv');
        self::assertCount(0, glob($this->pacingDirectory . '-owed/*') ?: [], 'a run that asks no connection writes nothing down');
    }

    /**
     * A run stopped while it sends the requests for a move it made has not told the servers of
     * it, so the move is sent from outside the run as the finished run sends it.
     */
    public function testAMoveARunIsStoppedInTheRequestsOfIsSentAgain(): void
    {
        $changes = [['kind' => 'file', 'oldPath' => 'C:/media/A/One/e1.mkv', 'newPath' => 'C:/media/B/One/e1.mkv']];
        $finished = [];
        $run = $this->plexNotifier([], $finished);
        $run->beginRun();
        $run->runAsksConnections(true);
        $run->movingFiles($changes[0]['oldPath'], $changes[0]['newPath'], false, false);
        $run->afterMoveOrRename($changes, true);
        $run->endRun();

        $sent = [];
        $stopped = $this->plexNotifier([], $sent, true);
        $stopped->beginRun();
        $stopped->runAsksConnections(true);
        $stopped->movingFiles($changes[0]['oldPath'], $changes[0]['newPath'], false, false);
        $stopped->afterMoveOrRename($changes, true);
        unset($stopped);
        self::assertSame([], $sent);

        $this->sendWhatStoppedRunsOwed($this->plexNotifier([], $sent));

        self::assertSame($finished, $sent);
    }

    /**
     * A title the stopped run asked about before the stop is not asked about again, and a title it
     * moved into afterwards is.
     */
    public function testATitleTheStoppedRunAskedAboutIsNotSentAgain(): void
    {
        $sent = [];
        $canceled = $this->plexNotifier([], $sent);
        $canceled->beginRun();
        $canceled->runAsksConnections(true);
        $canceled->movingFiles('C:/media/A/One/e1.mkv', 'C:/media/B/One/e1.mkv', false, false);
        $canceled->afterMoveOrRename([['kind' => 'file', 'oldPath' => 'C:/media/A/One/e1.mkv', 'newPath' => 'C:/media/B/One/e1.mkv']], true);
        $told = count($sent);
        $canceled->movingFiles('C:/media/A/Two/e1.mkv', 'C:/media/B/Two/e1.mkv', false, false);
        unset($canceled);

        $this->sendWhatStoppedRunsOwed($this->plexNotifier([], $sent));

        self::assertSame([['7', '/srv/media/B/One']], array_slice($sent, 0, $told));
        self::assertSame([['7', '/srv/media/B/Two']], array_slice($sent, $told));
    }

    /**
     * A run that asks connections to rescan writes down each title folder whose file records it kept, by
     * the title folder, and one that does not ask writes nothing.
     */
    public function testARunWritesDownTheTitlesWhoseFileRecordsItKept(): void
    {
        $sent = [];
        $asks = $this->plexNotifier([], $sent);
        $asks->beginRun();
        $asks->runAsksConnections(true);
        $asks->recordsKept('C:/media/A/One');
        $asks->recordsKept('C:/media/A/One');
        unset($asks);
        $file = $this->ledgerFiles()[0] ?? '';
        self::assertSame(1, substr_count((string) file_get_contents($file), 'F ' . rawurlencode('C:/media/A/One') . "\n"));
        foreach ($this->ledgerFiles() as $left) {
            unlink($left);
        }

        $off = $this->plexNotifier([], $sent);
        $off->beginRun();
        $off->runAsksConnections(false);
        $off->recordsKept('C:/media/A/One');
        self::assertSame([], $this->ledgerFiles());
    }

    /**
     * A batch writes the title folders its files go between down once, with the files of each, before the
     * first of them moves, and a file that moves later finds its folders written and writes nothing more.
     */
    public function testABatchWritesItsTitleFoldersDownOnceBeforeItsFilesMove(): void
    {
        $sent = [];
        $asks = $this->plexNotifier([], $sent);
        $asks->beginRun();
        $asks->runAsksConnections(true);
        $asks->movingFilesAhead([['C:/media/A/One/e1.mkv', 'C:/media/B/One/e1.mkv'], ['C:/media/A/One/e2.mkv', 'C:/media/B/One/e2.mkv'], ['C:/media/A/Two/e1.mkv', 'C:/media/B/Two/e1.mkv']]);
        $asks->movingFiles('C:/media/A/One/e1.mkv', 'C:/media/B/One/e1.mkv', false, false);
        $asks->movingFilesAhead([['C:/media/A/One/e3.mkv', 'C:/media/B/One/e3.mkv']]);
        unset($asks);
        $lines = explode("\n", trim((string) file_get_contents($this->ledgerFiles()[0] ?? '')));

        self::assertSame(['P', 'W', 'W', 'P', 'W'], array_map(static fn(string $line): string => explode(' ', $line)[0], $lines));
        self::assertStringStartsWith('P ' . rawurlencode('C:/media/A/One') . ' ' . rawurlencode('C:/media/B/One') . ' ', $lines[0]);
        foreach ($this->ledgerFiles() as $left) {
            unlink($left);
        }

        $off = $this->plexNotifier([], $sent);
        $off->beginRun();
        $off->runAsksConnections(false);
        $off->movingFilesAhead([['C:/media/A/One/e1.mkv', 'C:/media/B/One/e1.mkv']]);
        self::assertSame([], $this->ledgerFiles());
    }

    /** A run that does not ask connections to rescan, and a dry run, write no move down, so a stop of either sends nothing. */
    public function testAStoppedRunThatAsksNoConnectionOrIsDrySendsNothingForItsMoves(): void
    {
        $sent = [];
        $off = $this->plexNotifier([], $sent);
        $off->beginRun();
        $off->runAsksConnections(false);
        $off->movingFiles('C:/media/A/One/e1.mkv', 'C:/media/B/One/e1.mkv', false, false);
        unset($off);
        [$dry] = $this->notifier([$this->connection('plex', 'plex')], dryRun: true);
        $dry->beginRun();
        $dry->runAsksConnections(true);
        $dry->movingFiles('C:/media/A/One/e1.mkv', 'C:/media/B/One/e1.mkv', false, false);
        unset($dry);

        self::assertSame([], $this->ledgerFiles());
        $this->sendWhatStoppedRunsOwed($this->plexNotifier([], $sent));
        self::assertSame([], $sent);
    }

    /**
     * A title a stopped run brought back whole into a title folder that holds nothing else is sent as
     * the finished run sends it, as a title folder the server does not hold yet, which Jellyfin and
     * Emby read their whole library for.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('jellyfinAndEmby')]
    public function testATitleAStoppedRunBroughtBackWholeIsSentAsTheFinishedRunSendsIt(string $type): void
    {
        $asked = function (array &$into): \Closure {
            return static function (string $baseUrl, string $token, array $updates) use (&$into): Result {
                $into[] = $updates;

                return Result::success();
            };
        };
        $finished = [];
        [$run, , $jellyfin] = $this->notifier([$this->connection($type, $type)]);
        $jellyfin->method('notifyLibraryUpdates')->willReturnCallback($asked($finished));
        $run->afterMoveOrRename([['kind' => 'file', 'oldPath' => 'D:/outside/Gone/e1.mkv', 'newPath' => 'C:/media/A/Gone/e1.mkv']], true);

        $owed = [];
        [$notifier, , $jellyfin] = $this->notifier([$this->connection($type, $type)]);
        $jellyfin->method('notifyLibraryUpdates')->willReturnCallback($asked($owed));
        $requests = $notifier->requestsOwedBy(new \App\MediaServer\Notify\RemovalLedgerContents([], [], [], [], [
            ['from' => 'D:/outside/Gone', 'to' => 'C:/media/A/Gone', 'arrived' => true, 'asksMediaManagers' => true],
        ]));
        foreach ($requests->requests as $request) {
            ($request->send)();
        }

        self::assertTrue($requests->isComplete);
        self::assertNotSame([], $finished);
        self::assertSame($finished, $owed);
    }

    /** The title a run was stopped in has its own copy, and the files of its folder that were told before count with it. */
    public function testTheTitleARunWasStoppedInIsAskedAboutAsItsCopiesNeed(): void
    {
        $sent = [];
        $copies = ['C:/media/A/One/S1/e1.mkv' => ['C:/media/B/One/S1/e1.mkv']];
        $folder = \App\Core\Utils\PathNormalizer::normalize($this->createTemporaryDirectory('stopped-in'));
        $canceled = $this->plexNotifier($copies, $sent);
        $canceled->beginRun();
        $canceled->removingFile('C:/media/A/One/S1/e2.mkv');
        $canceled->removingFile('C:/media/A/One/S1/e1.mkv');
        $canceled->removingFile($folder . '/back.mkv');
        $canceled->filePutBack($folder . '/back.mkv');
        unset($canceled);

        $this->sendWhatStoppedRunsOwed($this->plexNotifier($copies, $sent));

        self::assertSame([['7', null]], $sent);
    }

    /** A run stopped between two requests sends the one that was left. */
    public function testARequestThatLeftBeforeTheStopIsNotSentAgain(): void
    {
        $sent = [];
        $notifier = $this->plexNotifier([], $sent);
        $key = "7\0/srv/media/A/One";
        $requests = $notifier->requestsOwedBy(new \App\MediaServer\Notify\RemovalLedgerContents(
            ['C:/media/A/One/one.mkv', 'C:/media/B/Two/two.mkv'],
            [],
            [],
            [\App\MediaServer\Notify\RemovalLedgerContents::requestKey('plex', $key) => true],
        ));

        self::assertSame(["7\0/srv/media/B/Two"], array_map(static fn(\App\MediaServer\Notify\OwedRequest $request): string => $request->key, $requests->requests));
        self::assertTrue($requests->isComplete);
    }

    /** A run stopped in a request may not have sent it, so it is asked for again. */
    public function testARequestARunIsStoppedInIsSentAgain(): void
    {
        $sent = [];
        $copies = ['C:/media/A/One/one.mkv' => ['C:/media/B/One/one.mkv']];
        $stopped = $this->plexNotifier($copies, $sent, true);
        $stopped->beginRun();
        $stopped->removingFile('C:/media/A/Two/two.mkv');
        $stopped->afterDelete(['C:/media/A/Two'], []);
        unset($stopped);
        $file = $this->ledgerFiles()[0] ?? '';
        self::assertStringNotContainsString("\nS ", (string) file_get_contents($file), 'nothing says that the request left');

        $this->sendWhatStoppedRunsOwed($this->plexNotifier($copies, $sent));

        self::assertSame([['7', '/srv/media/A/Two']], $sent);
    }

    /** A Plex that is not up yet cannot say which sections hold the files. */
    public function testWhatAStoppedRunOwesIsNotCompleteWhileTheServerDoesNotAnswer(): void
    {
        [$notifier, $plex] = $this->notifier([$this->connection('plex', 'plex')], copies: $this->copies([]));
        $plex->expects(self::once())->method('getSections')->willReturn(Result::commandFailure('refused'));
        $contents = new \App\MediaServer\Notify\RemovalLedgerContents(['C:/media/A/One/one.mkv'], [], [], []);

        $owed = $notifier->requestsOwedBy($contents);

        self::assertSame([], $owed->requests);
        self::assertFalse($owed->isComplete);
    }

    /** A batch that throws reaches no {@see MediaServerNotifier::afterDelete()}, and the run's end sends for it. */
    public function testARunThatFailsPartwaySendsForTheFilesItRemovedUntilThen(): void
    {
        $sent = [];
        $notifier = $this->plexNotifier(['C:/media/A/One/one.mkv' => ['C:/media/B/One/one.mkv']], $sent);
        $notifier->beginRun();
        $notifier->removingFile('C:/media/A/One/one.mkv');
        $notifier->afterDelete(['C:/media/A/One'], ['C:/media/A/One/one.mkv']);
        $notifier->removingFile('C:/media/A/Two/two.mkv');
        self::assertSame('C:/media/A/One', $notifier->pathOwedAtRunEnd());
        $notifier->endRun();

        self::assertSame([['7', '/srv/media/A/Two'], ['7', null]], $sent);
        self::assertSame([], $this->ledgerFiles());
        $this->sendWhatStoppedRunsOwed($notifier);
        self::assertCount(2, $sent);
    }

    public function testARunThatFailsInItsFirstTitleNamesItAsWhatItSendsFor(): void
    {
        $sent = [];
        $notifier = $this->plexNotifier([], $sent);
        $notifier->beginRun();
        self::assertNull($notifier->pathOwedAtRunEnd());
        $notifier->removingFile('C:/media/A/Two/two.mkv');
        self::assertSame('C:/media/A/Two/two.mkv', $notifier->pathOwedAtRunEnd());
        $notifier->endRun();

        self::assertSame([['7', '/srv/media/A/Two']], $sent);
    }

    /** A run that ends by itself sends as it always did, and leaves nothing. */
    public function testARunThatEndsLeavesNoLedger(): void
    {
        $sent = [];
        $notifier = $this->plexNotifier(['C:/media/A/One/one.mkv' => ['C:/media/B/One/one.mkv']], $sent);
        $notifier->beginRun();
        $notifier->removingFile('C:/media/A/One/one.mkv');
        self::assertCount(1, glob($this->pacingDirectory . '-owed/*') ?: []);
        $notifier->afterDelete(['C:/media/A/One'], ['C:/media/A/One/one.mkv']);
        $notifier->removingFile('C:/media/A/Alone/alone.mkv');
        $notifier->afterDelete(['C:/media/A/Alone'], ['C:/media/A/Alone/alone.mkv']);
        $notifier->endRun();

        self::assertSame([['7', '/srv/media/A/Alone'], ['7', null]], $sent);
        self::assertSame([], $this->ledgerFiles());
    }

    /** Jellyfin and Emby hold nothing, so a stopped run owes them nothing. */
    public function testAServerThatHoldsNothingIsToldNothingOfAStoppedRun(): void
    {
        [$notifier, , $jellyfin] = $this->notifier([$this->connection('jellyfin', 'jellyfin'), $this->connection('emby', 'emby')]);
        $jellyfin->expects(self::never())->method('notifyLibraryUpdates');
        $notifier->beginRun();
        $notifier->removingFile('C:/media/A/One/one.mkv');
        self::assertSame([], $this->ledgerFiles());
        $notifier->endRun();

        self::assertSame([], $notifier->requestsOwedBy(new \App\MediaServer\Notify\RemovalLedgerContents(
            ['C:/media/A/One/one.mkv'],
            [],
            [['connectionId' => 'jellyfin', 'key' => 'section 7']],
            [],
        ))->requests);
    }

    /** A connection that is not asked, a run that is not open, and a dry run write nothing down. */
    public function testOnlyAnOpenRunThatASeverIsAskedForIsWrittenDown(): void
    {
        [$off] = $this->notifier([$this->connection('plex', 'plex', false)]);
        $off->beginRun();
        $off->removingFile('C:/media/A/One/one.mkv');
        [$dry] = $this->notifier([$this->connection('plex', 'plex')], dryRun: true);
        $dry->beginRun();
        $dry->removingFile('C:/media/A/One/one.mkv');
        [$closed] = $this->notifier([$this->connection('plex', 'plex')]);
        $closed->removingFile('C:/media/A/One/one.mkv');
        $closed->filePutBack('C:/media/A/One/one.mkv');

        self::assertSame([], $this->ledgerFiles());
    }

    /** A held request of a connection that is gone, or is not asked any more, is dropped. */
    public function testAHeldRequestOfAConnectionThatIsOffIsDropped(): void
    {
        [$notifier, $plex] = $this->notifier([$this->connection('plex', 'plex', false), $this->connection('movies', 'plex')]);
        $plex->method('getSections')->willReturn(Result::successWithArray([['key' => '9', 'Location' => [['path' => '/srv/media']]]]));
        $plex->expects(self::once())->method('refreshSection')->with('http://movies', 'token', '9')->willReturn(Result::success());
        $held = static fn(string $id, string $key): array => ['connectionId' => $id, 'key' => $key];

        foreach ($notifier->requestsOwedBy(new \App\MediaServer\Notify\RemovalLedgerContents([], [], [$held('plex', 'section 7'), $held('gone', 'section 8'), $held('movies', 'section 9'), $held('movies', 'another key')], []))->requests as $request) {
            ($request->send)();
        }
    }

    /** A held scan waits for a Plex that does not answer, as the rest of what a run owes does. */
    public function testAHeldRequestIsNotCompleteWhileTheServerDoesNotAnswer(): void
    {
        [$notifier, $plex] = $this->notifier([$this->connection('plex', 'plex')]);
        $plex->method('getSections')->willReturn(Result::commandFailure('refused'));
        $plex->expects(self::never())->method('refreshSection');

        $owed = $notifier->requestsOwedBy(new \App\MediaServer\Notify\RemovalLedgerContents([], [], [['connectionId' => 'plex', 'key' => 'section 7']], []));

        self::assertFalse($owed->isComplete);
    }

    /** Nothing is held when no run is open, because nothing would send it. */
    public function testADeleteOutsideARunAsksAtOnce(): void
    {
        $sent = [];
        $this->plexNotifier(['C:/media/A/One/one.mkv' => ['C:/media/B/One/one.mkv']], $sent)
            ->afterDelete(['C:/media/A/One'], ['C:/media/A/One/one.mkv']);

        self::assertSame([['7', null]], $sent);
    }

    /** What an interrupted run left is not sent by the next one. */
    public function testARunForgetsWhatTheOneBeforeItOwed(): void
    {
        $sent = [];
        $notifier = $this->plexNotifier(['C:/media/A/One/one.mkv' => ['C:/media/B/One/one.mkv']], $sent);
        $notifier->beginRun();
        $notifier->afterDelete(['C:/media/A/One'], ['C:/media/A/One/one.mkv']);
        $notifier->beginRun();
        $notifier->endRun();

        self::assertSame([], $sent);
    }

    /** A folder that is still there is asked for as it is, whatever copies its files have. */
    public function testAFolderThatStayedIsAskedForItself(): void
    {
        $sent = [];
        $folder = $this->createTemporaryDirectory('kept-folder');
        $file = $folder . '/one.mkv';
        $copies = $this->createMock(MediaServerItemCopyRepository::class);
        $copies->expects(self::never())->method('copiesOf');
        [$notifier, $plex] = $this->notifier([$this->connection('plex', 'plex')], copies: $copies);
        $plex->method('getSections')->willReturn(Result::successWithArray([['key' => '7', 'Location' => [['path' => dirname($folder)]]]]));
        $plex->method('refreshSectionPath')->willReturnCallback(static function (string $baseUrl, string $token, string $sectionKey, string $path) use (&$sent): Result {
            $sent[] = $path;
            return Result::success();
        });
        $plex->expects(self::never())->method('refreshSection');

        $notifier->beginRun();
        $notifier->afterDelete([$folder], [$file]);
        $notifier->endRun();

        self::assertSame([\App\Core\Utils\PathNormalizer::normalize($folder)], $sent);
    }

    /** @return iterable<string, array{\App\Connections\Registry\ScanRequests|null, string|null, bool}> */
    public static function emptiedFolders(): iterable
    {
        yield 'no media manager' => [null, null, false];
        $asked = \App\Connections\Registry\ScanRequests::App;
        yield 'a media manager' => [$asked, null, true];
        yield 'a media manager that is not asked' => [\App\Connections\Registry\ScanRequests::Off, null, false];
        yield 'a media manager, and a subfolder' => [$asked, 'Subs', true];
        yield 'a media manager, and a file' => [$asked, 'poster.jpg', false];
        yield 'a media manager, and a file below' => [$asked, 'Subs/one.srt', false];
    }

    /** A media manager can delete the folder its rescan finds with no file, before Plex has read it. */
    #[\PHPUnit\Framework\Attributes\DataProvider('emptiedFolders')]
    public function testAnEmptiedFolderAMediaManagerCoversCountsAsGone(?\App\Connections\Registry\ScanRequests $mediaManager, ?string $kept, bool $whole): void
    {
        $folder = \App\Core\Utils\PathNormalizer::normalize($this->createTemporaryDirectory('emptied-folder'));
        if ($kept !== null) {
            mkdir($folder . '/Subs');
            if ($kept !== 'Subs') {
                touch($folder . '/' . $kept);
            }
        }
        $file = $folder . '/one.mkv';
        $libraries = self::createStub(LibraryRegistry::class);
        $libraries->method('findLibraryPathForPath')->willReturn($this->libraryPath());
        $libraries->method('resolveConnectionForPath')->willReturn($mediaManager === null
            ? null
            : new Connection('radarr', 'Radarr', 'radarr', true, 'host', 7878, false, '', 'key', '', scanRequests: $mediaManager));
        [$notifier, $plex] = $this->notifier(
            [$this->connection('plex', 'plex')],
            libraryRegistry: $libraries,
            copies: $this->copies([$file => ['C:/media/B/One/one.mkv']]),
        );
        $plex->method('getSections')->willReturn(Result::successWithArray([
            ['key' => '7', 'Location' => [['path' => dirname($folder)], ['path' => '/srv/media/B']]],
        ]));
        $plex->expects(self::exactly($whole ? 0 : 1))->method('refreshSectionPath')->willReturn(Result::success());
        $plex->expects(self::exactly($whole ? 1 : 0))->method('refreshSection')->willReturn(Result::success());

        $notifier->afterDelete([$folder], [$file]);
    }

    /**
     * The second copy goes in the same run. Plex still lists the first one's files, so a season
     * of the second that stays would go with a scan of the folder that went.
     */
    public function testACopyDeletedEarlierInTheRunStillCounts(): void
    {
        $sent = [];
        $notifier = $this->plexNotifier(['C:/media/A/One/S1/e1.mkv' => ['C:/media/B/One/S1/e1.mkv']], $sent);
        $notifier->beginRun();
        $notifier->afterDelete(['C:/media/A/One/S1'], ['C:/media/A/One/S1/e1.mkv']);
        $notifier->afterDelete(['C:/media/B/One/S1'], ['C:/media/B/One/S1/e1.mkv']);
        $notifier->endRun();

        self::assertSame([['7', null]], $sent);
    }

    /** A failed lookup asks for the whole library, because that scan loses no copy. */
    public function testAFailedCopyLookupAsksForTheWholeLibraryOfSeveralFolders(): void
    {
        $copies = self::createStub(MediaServerItemCopyRepository::class);
        $copies->method('copiesOf')->willReturn(Result::databaseFailure('locked'));
        [$notifier, $plex] = $this->notifier([$this->connection('plex', 'plex')], copies: $copies);
        $plex->method('getSections')->willReturn(Result::successWithArray([
            ['key' => '7', 'Location' => [['path' => '/srv/media'], ['path' => '/srv/other']]],
            ['key' => '8', 'Location' => [['path' => '/srv/media']]],
        ]));
        $plex->expects(self::once())->method('refreshSectionPath')->with('http://plex', 'token', '8', '/srv/media/One')->willReturn(Result::success());
        $plex->expects(self::once())->method('refreshSection')->with('http://plex', 'token', '7')->willReturn(Result::success());

        $notifier->afterDelete(['C:/media/One'], ['C:/media/One/one.mkv']);
    }

    /** Jellyfin is told of the folder whether or not a copy stays. */
    public function testJellyfinIsToldOfTheDeletedFolderBesideACopy(): void
    {
        [$notifier, , $jellyfin] = $this->notifier(
            [$this->connection('jellyfin', 'jellyfin')],
            copies: $this->copies(['C:/media/A/One/one.mkv' => ['C:/media/B/One/one.mkv']]),
        );
        $jellyfin->expects(self::once())->method('notifyLibraryUpdates')->with(
            'http://jellyfin',
            'token',
            [['path' => '/srv/media/A/One', 'type' => MediaServerUpdateType::Deleted]],
        )->willReturn(Result::success());

        $notifier->beginRun();
        $notifier->afterDelete(['C:/media/A/One'], ['C:/media/A/One/one.mkv']);
        self::assertNull($notifier->pathOwedAtRunEnd());
    }

    /** No copy is looked up where no server asks another way beside one. */
    public function testNoCopyIsLookedUpForAServerThatDoesNotMind(): void
    {
        $copies = $this->createMock(MediaServerItemCopyRepository::class);
        $copies->expects(self::never())->method('copiesOf');
        [$notifier, , $jellyfin] = $this->notifier([$this->connection('jellyfin', 'jellyfin'), $this->connection('plex', 'plex', false)], copies: $copies);
        $jellyfin->expects(self::once())->method('notifyLibraryUpdates')->willReturn(Result::success());

        $notifier->afterDelete(['C:/media/A/One'], ['C:/media/A/One/one.mkv']);
    }

    /** The batch whose files emptied the folder need not be the one that held the copied file. */
    public function testTheFilesOfEarlierBatchesCountWhenTheirFolderGoes(): void
    {
        $sent = [];
        $folder = \App\Core\Utils\PathNormalizer::normalize($this->createTemporaryDirectory('two-batches')) . '/S1';
        mkdir($folder);
        [$notifier, $plex] = $this->notifier([$this->connection('plex', 'plex')], copies: $this->copies([$folder . '/e1.mkv' => ['C:/media/B/S1/e1.mkv']]));
        $plex->method('getSections')->willReturn(Result::successWithArray([
            ['key' => '7', 'Location' => [['path' => dirname($folder)], ['path' => '/srv/media/B']]],
        ]));
        $plex->method('refreshSectionPath')->willReturnCallback(static function () use (&$sent): Result {
            $sent[] = 'folder';
            return Result::success();
        });
        $plex->method('refreshSection')->willReturnCallback(static function () use (&$sent): Result {
            $sent[] = 'section';
            return Result::success();
        });

        $notifier->beginRun();
        $notifier->afterDelete([$folder], [$folder . '/e1.mkv']);
        rmdir($folder);
        $notifier->afterDelete([$folder], [$folder . '/e2.mkv']);
        $notifier->endRun();

        self::assertSame(['folder', 'section'], $sent);
    }

    /** One server's failed scan does not stop the next server's. */
    public function testAnOwedRequestThatThrowsDoesNotStopTheNext(): void
    {
        [$notifier, $plex] = $this->notifier(
            [$this->connection('plex', 'plex'), $this->connection('movies', 'plex')],
            copies: $this->copies(['C:/media/A/One/one.mkv' => ['C:/media/B/One/one.mkv']]),
        );
        $plex->method('getSections')->willReturn(Result::successWithArray([
            ['key' => '7', 'Location' => [['path' => '/srv/media/A'], ['path' => '/srv/media/B']]],
        ]));
        $plex->expects(self::exactly(2))->method('refreshSection')->willThrowException(new \RuntimeException('gone'));

        $notifier->beginRun();
        $notifier->afterDelete(['C:/media/A/One'], ['C:/media/A/One/one.mkv']);
        $notifier->endRun();

        self::assertSame([
            'Notification failed for Plex: gone',
            'Notification failed for Movies: gone',
        ], $this->spyLogger->messagesAt(LogLevel::Error));
    }

    /**
     * A delete notifies the title folder ITSELF, not its parent. The deleted directory is
     * the scope the server has to re-read, and probing the filesystem for it would find
     * nothing and walk up one level.
     *
     * The path list is also filtered: a blank entry is not a notification for `/`.
     */
    public function testDeleteNotifiesTheDeletedDirectoryItselfAndDropsBlankPaths(): void
    {
        [$notifier, $plex, $jellyfin] = $this->notifier([
            $this->connection('jellyfin', 'jellyfin'),
        ]);
        $plex->expects(self::never())->method('refreshSectionPath');
        $jellyfin->expects(self::once())->method('notifyLibraryUpdates')->with(
            'http://jellyfin',
            'token',
            [['path' => '/srv/media/Gone Show', 'type' => MediaServerUpdateType::Deleted]],
        )->willReturn(Result::success());

        $notifier->afterDelete(['', 'C:/media/Gone Show'], []);
    }

    /**
     * A rename inside one folder produces a Deleted and a Created for the SAME directory,
     * and both have to survive coalescing.
     *
     * The batch key is `type + " " + directory` precisely so they do not collapse: keyed by
     * directory alone the pair becomes one update, and whichever event is written last is
     * the only one the server hears about.
     */
    public function testARenameWithinOneFolderSendsBothTheRemovalAndTheAddition(): void
    {
        [$notifier, $plex, $jellyfin] = $this->notifier([
            $this->connection('jellyfin', 'jellyfin'),
        ]);
        $plex->expects(self::never())->method('refreshSectionPath');
        $jellyfin->expects(self::once())->method('notifyLibraryUpdates')->with(
            'http://jellyfin',
            'token',
            [
                ['path' => '/srv/media/Show', 'type' => MediaServerUpdateType::Deleted],
                ['path' => '/srv/media/Show', 'type' => MediaServerUpdateType::Created],
            ],
        )->willReturn(Result::success());

        $notifier->afterMoveOrRename(
            [['kind' => 'file', 'oldPath' => 'C:/media/Show/old.mkv', 'newPath' => 'C:/media/Show/new.mkv']],
            true,
        );
    }

    /**
     * Plex is sent a library scan of the new folder, never forced, and is never asked for the old
     * one, not even through the folder above both. Jellyfin is told as it always was.
     */
    public function testARenamedFolderIsSentALibraryScanAndItsOldFolderIsNot(): void
    {
        [$notifier, $plex, $jellyfin] = $this->notifier([$this->connection('plex', 'plex'), $this->connection('jellyfin', 'jellyfin')]);
        $sent = $this->plexSections($plex, ['7' => ['/srv/media/TV', '/srv/media/More TV']]);
        $jellyfin->expects(self::once())->method('notifyLibraryUpdates')->with('http://jellyfin', 'token', [
            ['path' => '/srv/media/TV', 'type' => MediaServerUpdateType::Deleted],
            ['path' => '/srv/media/TV/New', 'type' => MediaServerUpdateType::Created],
            ['path' => '/srv/media/More TV/Show', 'type' => MediaServerUpdateType::Created],
        ])->willReturn(Result::success());

        $notifier->afterMoveOrRename([
            ['kind' => 'folder', 'oldPath' => 'C:/media/TV/Old', 'newPath' => 'C:/media/TV/New'],
            ['kind' => 'folder', 'oldPath' => 'C:/media/TV/Show', 'newPath' => 'C:/media/More TV/Show'],
        ], true);

        self::assertSame([['7', '/srv/media/TV/New'], ['7', '/srv/media/More TV/Show']], $sent->getArrayCopy());
    }

    /** A title that left a Plex library is missing there, so that library is asked for its old folder, and last. */
    public function testAFolderMovedToAnotherPlexLibraryIsAskedForInBoth(): void
    {
        [$notifier, $plex] = $this->notifier([$this->connection('plex', 'plex')]);
        $sent = $this->plexSections($plex, ['7' => ['/srv/media/TV'], '8' => ['/srv/media/Anime'], '9' => ['/srv/media']]);

        $notifier->afterMoveOrRename([['kind' => 'folder', 'oldPath' => 'C:/media/TV/Show', 'newPath' => 'C:/media/Anime/Show']], true);

        self::assertSame([['8', '/srv/media/Anime/Show'], ['9', '/srv/media/Anime/Show'], ['7', '/srv/media/TV/Show']], $sent->getArrayCopy());
    }

    /**
     * Files moved or renamed one by one are sent one library scan of their title folder, and a
     * folder moved into the library's own folder is sent as one library scan of that folder.
     */
    public function testMovedFilesAreAskedForPlainlyAndALibraryRootIsLeftOut(): void
    {
        [$notifier, $plex] = $this->notifier([$this->connection('plex', 'plex')]);
        $sent = $this->plexSections($plex, ['7' => ['/srv/media/TV']]);

        $notifier->afterMoveOrRename([
            ['kind' => 'file', 'oldPath' => 'C:/media/TV/Show/a.mkv', 'newPath' => 'C:/media/TV/Show/b.mkv'],
            ['kind' => 'file', 'oldPath' => 'C:/media/TV/Show/Season 1/c.mkv', 'newPath' => 'C:/media/TV/Show/Season 2/c.mkv'],
            ['kind' => 'folder', 'oldPath' => 'C:/media/TV/Box', 'newPath' => 'C:/media/TV'],
        ], true);

        self::assertSame([['7', '/srv/media/TV/Show'], ['7', '/srv/media/TV']], $sent->getArrayCopy());
    }

    /** A scan's moved titles follow the same rule, and a title files also left is asked for last. */
    public function testAScansMoveSourceIsNotAskedForInTheLibraryItsFilesStayedIn(): void
    {
        [$notifier, $plex] = $this->notifier([$this->connection('plex', 'plex')]);
        $sent = $this->plexSections($plex, ['7' => ['/srv/media/TV'], '8' => ['/srv/media/Anime']]);

        $notifier->afterScanLedger(['C:/media/TV/Left', 'C:/media/TV/New', 'C:/media/Anime/Gone'], 'watch', [
            'C:/media/TV/Old' => ['C:/media/TV/New'],
            'C:/media/TV/Left' => ['C:/media/TV/New'],
            'C:/media/TV/Gone' => ['C:/media/Anime/Gone'],
        ]);

        self::assertSame([
            ['7', '/srv/media/TV/New'],
            ['8', '/srv/media/Anime/Gone'],
            ['7', '/srv/media/TV/Left'],
            ['7', '/srv/media/TV/Gone'],
        ], $sent->getArrayCopy());
    }

    /**
     * A title folder that was moved away since is not asked of Plex, and neither is the folder
     * above it, which Plex would read before the folder the title is in now. Jellyfin is told of
     * the folder above as it always was, and a follow-up read asks no server.
     */
    public function testAVanishedFolderAsksPlexForNothing(): void
    {
        $root = \App\Core\Utils\PathNormalizer::normalize($this->createTemporaryDirectory('notifier-gone'));
        mkdir($root . '/Show');
        $connections = array_map(static fn(string $type): Connection => new Connection($type, ucfirst($type), $type, true, $type, 1, false, '', 'token', '', pathMappings: [['remote' => '/srv/media', 'local' => $root]], scanRequests: \App\Connections\Registry\ScanRequests::All), ['plex', 'jellyfin']);
        [$notifier, $plex, $jellyfin] = $this->notifier($connections, new LibraryPath($root, 'series', 1, null, false, ['plex', 'jellyfin']));
        $sent = $this->plexSections($plex, ['7' => ['/srv/media']]);
        $told = [];
        $jellyfin->method('notifyLibraryUpdates')->willReturnCallback(
            static function (string $baseUrl, string $token, array $updates) use (&$told): Result {
                $told[] = array_map(
                    static fn(mixed $update): array => is_array($update) && $update['type'] instanceof MediaServerUpdateType
                        ? [$update['path'], $update['type']->value, count($update)]
                        : [],
                    $updates,
                );

                return Result::success();
            },
        );

        $notifier->afterInPlaceChange([$root . '/Show', $root . '/Moved Show', $root . '/Moved Show/Season 1']);
        self::assertSame(['Jellyfin'], $notifier->rescanOnRequest([$root . '/Moved Show']));
        $notifier->afterScanLedger([$root . '/Moved Show', $root . '/Show'], 'watch');
        self::assertSame([['7', '/srv/media/Show'], ['7', '/srv/media/Show']], $sent->getArrayCopy());
        self::assertSame([
            [['/srv/media/Show', 'Modified', 2], ['/srv/media/', 'Modified', 2], ['/srv/media/Moved Show', 'Modified', 2]],
            [['/srv/media/', 'Modified', 2]],
            [['/srv/media/Moved Show', 'Created', 2], ['/srv/media/Show', 'Created', 2]],
        ], $told);

        self::assertSame([$root . '/Show'], $notifier->rescanTitlesFor('plex', [$root . '/Moved Show', $root . '/Show', $root . '/Gone/Show']));
        self::assertSame([], $notifier->rescanTitlesFor('plex', [$root . '/Moved Show']));
        self::assertSame(['7', '/srv/media/Show'], $sent[2] ?? null);
        self::assertCount(3, $sent);
    }

    /** A share that does not answer says nothing about a folder in it, so the folder is asked for. */
    public function testAFolderOfALibraryThatDoesNotAnswerIsAskedFor(): void
    {
        [$notifier, $plex] = $this->notifier([$this->connection('plex', 'plex')]);
        $sent = $this->plexSections($plex, ['7' => ['/srv/media']]);

        self::assertSame(['Plex'], $notifier->rescanOnRequest(['C:/media/Show/Season 1']));
        self::assertSame(['C:/media/Show'], $notifier->rescanTitlesFor('plex', ['C:/media/Show']));
        self::assertSame([['7', '/srv/media/Show'], ['7', '/srv/media/Show']], $sent->getArrayCopy());
    }

    /** Two connections may each map one folder of one Plex library, and neither asks for the old folder. */
    public function testAMoveBetweenTwoConnectionsOfOnePlexAsksForNoOldFolder(): void
    {
        $tv = new Connection('shows', 'Shows', 'plex', true, 'plex', 1, false, '', 'token', '', pathMappings: [['remote' => '/srv/tv', 'local' => 'C:/tv']], scanRequests: \App\Connections\Registry\ScanRequests::App);
        $anime = new Connection('movies', 'Anime', 'plex', true, 'plex', 1, false, '', 'token', '', pathMappings: [['remote' => '/srv/anime', 'local' => 'C:/anime']], scanRequests: \App\Connections\Registry\ScanRequests::App);
        $other = new Connection('plex', 'Other Plex', 'plex', true, 'other', 1, false, '', 'token', '', pathMappings: [['remote' => '/srv/tv', 'local' => 'C:/anime']], scanRequests: \App\Connections\Registry\ScanRequests::Off);
        $libraries = self::createStub(LibraryRegistry::class);
        $libraries->method('findLibraryPathForPath')->willReturnCallback(static fn(string $path): LibraryPath => new LibraryPath('C:/x', 'series', 1, null, false, [str_contains($path, 'anime') ? 'movies' : 'shows']));
        [$notifier, $plex] = $this->notifier([$tv, $anime, $other], baseUrlSource: static fn(Connection $connection): string => 'http://' . $connection->address, libraryRegistry: $libraries);
        $sent = $this->plexSections($plex, ['7' => ['/srv/tv', '/srv/anime']]);

        $notifier->afterMoveOrRename([['kind' => 'folder', 'oldPath' => 'C:/tv/Show', 'newPath' => 'C:/anime/Show']], true);

        self::assertSame([['7', '/srv/anime/Show']], $sent->getArrayCopy());
    }

    /** Files of one folder that went to two libraries leave it unasked in the one some stayed in. */
    public function testAFolderWhoseFilesSplitIsNotAskedForWhereSomeStayed(): void
    {
        [$notifier, $plex] = $this->notifier([$this->connection('plex', 'plex')]);
        $sent = $this->plexSections($plex, ['7' => ['/srv/media/TV'], '8' => ['/srv/media/Anime']]);

        $notifier->afterMoveOrRename([
            ['kind' => 'file', 'oldPath' => 'C:/media/TV/Show/1.mkv', 'newPath' => 'C:/media/TV/New/1.mkv'],
            ['kind' => 'file', 'oldPath' => 'C:/media/TV/Show/2.mkv', 'newPath' => 'C:/media/Anime/New/2.mkv'],
        ], true);

        self::assertSame([['7', '/srv/media/TV/New'], ['8', '/srv/media/Anime/New']], $sent->getArrayCopy());
    }

    /** One warning for the folder, however many of its files were renamed. */
    public function testFilesRenamedInAFolderNoPlexLibraryHoldsWarnOnceAFolder(): void
    {
        [$notifier, $plex] = $this->notifier([$this->connection('plex', 'plex')]);
        $sent = $this->plexSections($plex, ['7' => ['/different']]);

        $notifier->afterMoveOrRename(array_map(
            static fn(int $n): array => ['kind' => 'file', 'oldPath' => 'C:/media/Show/a' . $n . '.mkv', 'newPath' => 'C:/media/Show/b' . $n . '.mkv'],
            range(1, 5),
        ), true);

        self::assertSame([], $sent->getArrayCopy());
        self::assertCount(2, $this->spyLogger->messagesAt(LogLevel::Warning), 'The new folder and the old one are one folder here, told as two updates.');
    }

    public function testItSaysWhetherAnyServerTakesTheAppsChanges(): void
    {
        $off = new Connection('off', 'Off', 'plex', true, 'host', 32400, false, '', 'key', '');
        [$none] = $this->notifier([$off]);
        self::assertFalse($none->takesAppChanges('C:/media/Show'));
        [$one] = $this->notifier([$off, $this->connection('plex', 'plex')]);
        self::assertTrue($one->takesAppChanges('C:/media/Show'));
    }

    /**
     * Gives the Plex double its sections and collects what it is asked to refresh.
     *
     * @param PlexApiClient&MockObject $plex
     * @param array<array-key, list<string>> $sections section key => folders
     * @return \ArrayObject<int, array{string, string, bool}>
     */
    private function plexSections(PlexApiClient $plex, array $sections): \ArrayObject
    {
        $plex->method('getSections')->willReturn(Result::successWithArray(array_map(
            static fn(int|string $key, array $folders): array => ['key' => (string) $key, 'Location' => array_map(static fn(string $folder): array => ['path' => $folder], $folders)],
            array_keys($sections),
            $sections,
        )));
        $sent = new \ArrayObject();
        $plex->method('refreshSectionPath')->willReturnCallback(static function (string $baseUrl, string $token, string $sectionKey, string $path, mixed ...$more) use ($sent): Result {
            self::assertSame([], $more, 'A library scan of a folder carries nothing but its path.');
            $sent->append([$sectionKey, $path]);

            return Result::success();
        });
        $plex->method('refreshSection')->willReturnCallback(static function (string $baseUrl, string $token, string $sectionKey) use ($sent): Result {
            $sent->append([$sectionKey, self::WHOLE_SECTION]);

            return Result::success();
        });

        return $sent;
    }

    public function testAMoveOrRenameWithNotifyOffSendsNothing(): void
    {
        [$notifier, $plex, $jellyfin] = $this->notifier([
            $this->connection('jellyfin', 'jellyfin'),
        ]);
        $plex->expects(self::never())->method('refreshSectionPath');
        $jellyfin->expects(self::never())->method('notifyLibraryUpdates');

        $notifier->afterMoveOrRename(
            [['kind' => 'folder', 'oldPath' => 'C:/media/Old', 'newPath' => 'C:/media/New']],
            false,
        );
    }

    /**
     * The type gate is one of four independent reasons to skip a connection, not a
     * condition that has to hold together with the others. A Sonarr connection is usable,
     * opted in, and in scope, and is still not a media server.
     */
    public function testAConnectionThatIsNotAMediaServerIsNeverNotifiedHoweverUsableItIs(): void
    {
        [$notifier, $plex, $jellyfin] = $this->notifier([
            $this->connection('sonarr', 'sonarr'),
            $this->connection('jellyfin', 'jellyfin'),
        ]);
        $plex->expects(self::never())->method('refreshSectionPath');
        $jellyfin->expects(self::once())->method('notifyLibraryUpdates')
            ->with('http://jellyfin', 'token', self::anything())
            ->willReturn(Result::success());

        $notifier->afterCopy(['C:/media/Show/episode.mkv']);
    }

    /**
     * A library path naming its connections is an ALLOW list. Reading it as a deny list
     * inverts every targeted assignment at once. The connections the user picked go quiet
     * and the ones they did not get the traffic.
     */
    public function testALibraryPathsConnectionListSelectsRatherThanExcludes(): void
    {
        [$notifier, $plex, $jellyfin] = $this->notifier(
            [$this->connection('jellyfin', 'jellyfin'), $this->connection('emby', 'emby')],
            $this->libraryPath(['jellyfin']),
        );
        $plex->expects(self::never())->method('refreshSectionPath');
        $jellyfin->expects(self::once())->method('notifyLibraryUpdates')
            ->with('http://jellyfin', 'token', self::anything())
            ->willReturn(Result::success());

        $notifier->afterCopy(['C:/media/Show/episode.mkv']);
    }

    // Pacing
    //
    // Plex takes one request per changed directory and turns each into queued scan work,
    // so a batch that touches many title folders is the burst the gap exists for. The
    // sleeps are asserted exactly; RecordingSleeper spends none of them.

    /**
     * Three changed folders are three Plex requests, and the gap goes BETWEEN them.
     * Two waits for three requests, never three. A pacer that waits before the first one
     * as well delays every notification the app sends by a second for nothing.
     */
    public function testAPlexBurstIsSpacedByTheConfiguredGap(): void
    {
        [$notifier, $plex, , , $sleeper] = $this->notifier(
            [$this->connection('plex', 'plex')],
            gapSource: static fn(): int => 1000,
        );
        $plex->method('getSections')->willReturn(Result::successWithArray([
            ['key' => '7', 'Location' => [['path' => '/srv/media']]],
        ]));
        $plex->expects(self::exactly(3))->method('refreshSectionPath')->willReturn(Result::success());

        $notifier->afterCopy([
            'C:/media/Alpha/episode.mkv',
            'C:/media/Beta/episode.mkv',
            'C:/media/Gamma/episode.mkv',
        ]);

        self::assertSame([1_000_000, 1_000_000], $sleeper->sleeps);
    }

    public function testAZeroGapSendsTheBurstBackToBack(): void
    {
        [$notifier, $plex, , , $sleeper] = $this->notifier(
            [$this->connection('plex', 'plex')],
            gapSource: static fn(): int => 0,
        );
        $plex->method('getSections')->willReturn(Result::successWithArray([
            ['key' => '7', 'Location' => [['path' => '/srv/media']]],
        ]));
        $plex->expects(self::exactly(3))->method('refreshSectionPath')->willReturn(Result::success());

        $notifier->afterCopy([
            'C:/media/Alpha/episode.mkv',
            'C:/media/Beta/episode.mkv',
            'C:/media/Gamma/episode.mkv',
        ]);

        self::assertSame([], $sleeper->sleeps);
    }

    /**
     * Two servers are two queues. Keying the gap on anything coarser than the connection
     * would make each server wait out the other's turn for no one's benefit.
     */
    public function testTwoMediaServersInOneDispatchDoNotWaitOnEachOther(): void
    {
        [$notifier, $plex, $jellyfin, , $sleeper] = $this->notifier(
            [$this->connection('plex', 'plex'), $this->connection('jellyfin', 'jellyfin')],
            gapSource: static fn(): int => 1000,
        );
        $plex->method('getSections')->willReturn(Result::successWithArray([
            ['key' => '7', 'Location' => [['path' => '/srv/media']]],
        ]));
        $plex->expects(self::once())->method('refreshSectionPath')->willReturn(Result::success());
        $jellyfin->expects(self::once())->method('notifyLibraryUpdates')->willReturn(Result::success());

        $notifier->afterCopy(['C:/media/Show/episode.mkv']);

        self::assertSame([], $sleeper->sleeps);
    }

    /**
     * The gap survives the end of a dispatch.
     *
     * A batch task finishes title groups one at a time and notifies once per group, so the
     * flood arrives as many single-request dispatches rather than one large one. Timing
     * state scoped to a dispatch would pace the case that never floods and miss the case
     * that does.
     */
    public function testTheGapHoldsBetweenSeparateDispatches(): void
    {
        [$notifier, , $jellyfin, , $sleeper] = $this->notifier(
            [$this->connection('jellyfin', 'jellyfin')],
            gapSource: static fn(): int => 1000,
        );
        $jellyfin->expects(self::exactly(2))->method('notifyLibraryUpdates')->willReturn(Result::success());

        $notifier->afterCopy(['C:/media/Alpha/episode.mkv']);
        $notifier->afterCopy(['C:/media/Beta/episode.mkv']);

        self::assertSame([1_000_000], $sleeper->sleeps);
    }

    /**
     * The gap is re-read per dispatch, so a saved change reaches the next batch in a
     * worker that never restarts. Latched in the constructor it would take a redeploy.
     */
    public function testAChangedGapReachesTheVeryNextDispatch(): void
    {
        $dispatches = 0;
        [$notifier, , $jellyfin, , $sleeper] = $this->notifier(
            [$this->connection('jellyfin', 'jellyfin')],
            gapSource: static function () use (&$dispatches): int {
                $dispatches++;

                return $dispatches === 1 ? 1000 : 250;
            },
        );
        $jellyfin->expects(self::exactly(2))->method('notifyLibraryUpdates')->willReturn(Result::success());

        $notifier->afterCopy(['C:/media/Alpha/episode.mkv']);
        $notifier->afterCopy(['C:/media/Beta/episode.mkv']);

        self::assertSame([250_000], $sleeper->sleeps, 'The second dispatch paced on the second reading, not the first.');
    }

    /**
     * The Plex sections read is a cached GET, not a scan request, and pacing it would make
     * the first notification to a connection pay for a lookup the server did not queue.
     */
    public function testTheCachedPlexSectionsReadIsNotPaced(): void
    {
        [$notifier, $plex, , , $sleeper] = $this->notifier(
            [$this->connection('plex', 'plex')],
            gapSource: static fn(): int => 1000,
        );
        $plex->expects(self::once())->method('getSections')->willReturn(Result::successWithArray([
            ['key' => '7', 'Location' => [['path' => '/srv/media']]],
        ]));
        $plex->expects(self::once())->method('refreshSectionPath')->willReturn(Result::success());

        $notifier->afterCopy(['C:/media/Show/episode.mkv']);

        self::assertSame([], $sleeper->sleeps);
    }

    /**
     * The gap belongs to the SERVER, not to the connection row.
     *
     * One Plex is commonly configured twice. One connection per library root, each with
     * its own path mapping, and both send to the same machine. Keyed on the connection id
     * each gets an independent gap, so the server is handed two requests at once while
     * both connections believe they are being polite.
     */
    public function testTwoConnectionsPointingAtOneServerShareTheGap(): void
    {
        [$notifier, $plex, , , $sleeper] = $this->notifier(
            [$this->connection('movies', 'plex'), $this->connectionAt('shows', 'plex', '/srv/other')],
            gapSource: static fn(): int => 1000,
            baseUrlSource: static fn(Connection $connection): string => 'http://one-plex:32400',
        );
        $plex->method('getSections')->willReturn(Result::successWithArray([
            ['key' => '7', 'Location' => [['path' => '/srv/media'], ['path' => '/srv/other']]],
        ]));
        $plex->expects(self::exactly(2))->method('refreshSectionPath')->willReturn(Result::success());

        $notifier->afterCopy(['C:/media/Show/episode.mkv']);

        self::assertSame([1_000_000], $sleeper->sleeps, 'The second connection waited behind the first.');
    }

    /** Two connections to one server that ask it for the same folder in one call send it once, as a run does. */
    public function testTwoConnectionsToOneServerAskForOneFolderOnce(): void
    {
        [$notifier, $plex] = $this->notifier(
            [$this->connection('movies', 'plex'), $this->connection('shows', 'plex')],
            baseUrlSource: static fn(Connection $connection): string => 'http://one-plex:32400',
        );
        $plex->method('getSections')->willReturn(Result::successWithArray([
            ['key' => '7', 'Location' => [['path' => '/srv/media']]],
        ]));
        $plex->expects(self::once())->method('refreshSectionPath')->willReturn(Result::success());

        $notifier->afterCopy(['C:/media/Show/episode.mkv']);
    }

    /**
     * A base URL that differs only in case or a trailing slash is the same server. Two
     * spellings of one address would otherwise buy two gaps.
     */
    public function testTheGapKeyIgnoresCaseAndATrailingSlash(): void
    {
        $urls = ['http://One-Plex:32400/', 'http://one-plex:32400'];
        [$notifier, $plex, , , $sleeper] = $this->notifier(
            [$this->connection('movies', 'plex'), $this->connectionAt('shows', 'plex', '/srv/other')],
            gapSource: static fn(): int => 1000,
            baseUrlSource: static function (Connection $connection) use (&$urls): string {
                return $connection->id === 'movies' ? $urls[0] : $urls[1];
            },
        );
        $plex->method('getSections')->willReturn(Result::successWithArray([
            ['key' => '7', 'Location' => [['path' => '/srv/media'], ['path' => '/srv/other']]],
        ]));
        $plex->expects(self::exactly(2))->method('refreshSectionPath')->willReturn(Result::success());

        $notifier->afterCopy(['C:/media/Show/episode.mkv']);

        self::assertSame([1_000_000], $sleeper->sleeps);
    }

    /**
     * The batch line reports what was actually spent, after the fact.
     *
     * Written before the loop it could only restate the setting, which says nothing about
     * the wait this dispatch inherited from another worker, and that is the wait that
     * explains a task running longer than its file work.
     */
    public function testThePacingLineReportsTheTotalActuallyWaited(): void
    {
        [$notifier, $plex] = $this->notifier(
            [$this->connection('plex', 'plex')],
            gapSource: static fn(): int => 1000,
        );
        $plex->method('getSections')->willReturn(Result::successWithArray([
            ['key' => '7', 'Location' => [['path' => '/srv/media']]],
        ]));
        $plex->expects(self::exactly(3))->method('refreshSectionPath')->willReturn(Result::success());

        $notifier->afterCopy([
            'C:/media/Alpha/episode.mkv',
            'C:/media/Beta/episode.mkv',
            'C:/media/Gamma/episode.mkv',
        ]);

        // Three requests, two gaps between them: 2.0s, not the 3.0s a per-request line
        // would have implied.
        self::assertSame(
            ['Spaced 3 scan requests to Plex by 1000ms, waiting 2.0s in total.'],
            $this->spyLogger->messagesAt(LogLevel::Debug),
        );
    }

    public function testNothingIsLoggedWhenTheBurstNeverWaited(): void
    {
        [$notifier, $plex] = $this->notifier(
            [$this->connection('plex', 'plex')],
            gapSource: static fn(): int => 0,
        );
        $plex->method('getSections')->willReturn(Result::successWithArray([
            ['key' => '7', 'Location' => [['path' => '/srv/media']]],
        ]));
        $plex->expects(self::exactly(3))->method('refreshSectionPath')->willReturn(Result::success());

        $notifier->afterCopy([
            'C:/media/Alpha/episode.mkv',
            'C:/media/Beta/episode.mkv',
            'C:/media/Gamma/episode.mkv',
        ]);

        self::assertSame([], $this->spyLogger->messagesAt(LogLevel::Info));
    }

    /**
     * The Jellyfin family sends one request for the whole batch, so its wait is whatever
     * the previous dispatch to that server left behind, and it says so in its own words
     * rather than claiming to have spaced a burst of one.
     */
    public function testTheJellyfinBranchReportsItsOwnInheritedWait(): void
    {
        [$notifier, , $jellyfin] = $this->notifier(
            [$this->connection('jellyfin', 'jellyfin')],
            gapSource: static fn(): int => 1000,
        );
        $jellyfin->expects(self::exactly(2))->method('notifyLibraryUpdates')->willReturn(Result::success());

        $notifier->afterCopy(['C:/media/Alpha/episode.mkv']);
        $notifier->afterCopy(['C:/media/Beta/episode.mkv']);

        self::assertSame(
            ['Waited 1.0s before notifying Jellyfin, holding the 1000ms gap.'],
            $this->spyLogger->messagesAt(LogLevel::Debug),
        );
    }

    /**
     * A batch of one request reports the wait it inherited, whichever server it went to.
     * Two connections on one Plex each send one refresh, and the second waits out the first.
     */
    public function testTwoConnectionsOnOneServerReportTheWaitTheSecondInherited(): void
    {
        [$notifier, $plex] = $this->notifier(
            [$this->connection('movies', 'plex'), $this->connectionAt('shows', 'plex', '/srv/other')],
            gapSource: static fn(): int => 1000,
            baseUrlSource: static fn(Connection $connection): string => 'http://one-plex:32400',
        );
        $plex->method('getSections')->willReturn(Result::successWithArray([
            ['key' => '7', 'Location' => [['path' => '/srv/media'], ['path' => '/srv/other']]],
        ]));
        $plex->expects(self::exactly(2))->method('refreshSectionPath')->willReturn(Result::success());

        $notifier->afterCopy(['C:/media/Show/episode.mkv']);

        self::assertSame(
            ['Waited 1.0s before notifying Shows, holding the 1000ms gap.'],
            $this->spyLogger->messagesAt(LogLevel::Debug),
        );
    }

    /** A media server type no module gives a notify client is named and skipped. */
    public function testAMediaServerWithNoClientIsSkippedWithAWarning(): void
    {
        $sleeper = new RecordingSleeper();
        $config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $config->method('settingInt')->willReturn(0);
        $libraries = self::createStub(LibraryRegistry::class);
        $libraries->method('findLibraryPathForPath')->willReturn($this->libraryPath());
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getConnections')->willReturn([$this->connection('emby', 'emby')]);
        $notifier = new MediaServerNotifier(
            $config,
            $runOptions,
            $libraries,
            $registry,
            new MediaServerNotifyClients([]),
            new RequestPacer($this->pacingDirectory, $this->spyLogger, $sleeper->now(...), $sleeper->sleep(...)),
            self::createStub(MediaServerItemCopyRepository::class),
            $this->ledgers(),
            $this->spyLogger,
            self::createStub(ResultHandler::class),
            self::createConfiguredStub(ServerKeyReader::class, ['current' => ServerKeys::byAddress()]),
        );

        self::assertSame([], $notifier->rescanOnRequest(['C:/media/Show/episode.mkv']));
        self::assertSame(
            ['No media server client speaks type "emby", so Emby was not notified.'],
            $this->spyLogger->messagesAt(LogLevel::Warning),
        );
    }

    /** Both the notification preference and dry run prevent outbound scan notifications. */
    public function testDisabledAndDryRunScanLedgersSendNoUpdates(): void
    {
        foreach ([[false, false], [true, true]] as [$scanNotify, $dryRun]) {
            [$notifier, $plex, $jellyfin] = $this->notifier([$this->connection('jellyfin', 'jellyfin', $scanNotify)], scanNotify: $scanNotify, dryRun: $dryRun);
            $plex->expects(self::never())->method('refreshSectionPath');
            $jellyfin->expects(self::never())->method('notifyLibraryUpdates');
            $notifier->afterScanLedger(['C:/media/Film'], 'manual');
        }
    }

    /** One unmapped notification leaves later mapped paths eligible for refresh. */
    public function testAnUnmatchedPlexPathDoesNotStopLaterRefreshes(): void
    {
        [$notifier, $plex] = $this->notifier([$this->connection('plex', 'plex')]);
        $plex->method('getSections')->willReturn(Result::successWithArray([
            ['key' => '7', 'Location' => [['path' => '/srv/media/Matched']]],
        ]));
        $plex->expects(self::once())->method('refreshSectionPath')->with('http://plex', 'token', '7', '/srv/media/Matched/Show')->willReturn(Result::success());
        $notifier->afterDelete(['C:/media/Unmatched/Show', 'C:/media/Matched/Show'], []);
    }

    /**
     * A change directly in a library's own folder, which no library scan of a folder below it
     * reaches, is sent to Plex as one library scan of that folder, as Plex names it, never of the
     * file, never of the section's other folders, and never a metadata refresh, whichever sender
     * asks. A library scan of the folder that holds the file walks no more than one of the whole
     * section, and less where the section has other folders (Plex 1.43.x, 782, lab guest 1515,
     * 2026-12-18). In a run it is sent once, at the run's end. A rescan a person asked for is sent as
     * a library scan of the folder.
     */
    public function testAChangeInALibrarysOwnFolderIsOneLibraryScanOfThatFolder(): void
    {
        [$notifier, $plex] = $this->notifier([$this->connection('plex', 'plex')]);
        $sent = $this->plexSections($plex, ['7' => ['/srv/media/TV/'], '8' => ['/srv/media/Movies', '/srv/more/Movies']]);

        $notifier->afterCopy(['C:/media/TV/Loose.mkv']);
        $notifier->afterInPlaceChange(['C:/media/Movies/Loose.mkv']);
        $notifier->afterRenumber(['C:/media/TV']);
        self::assertSame([['7', '/srv/media/TV/'], ['8', '/srv/media/Movies'], ['7', '/srv/media/TV/']], $sent->getArrayCopy());

        $sent->exchangeArray([]);
        $notifier->beginRun();
        $notifier->afterCopy(['C:/media/TV/One.mkv']);
        $notifier->afterCopy(['C:/media/TV/Two.mkv']);
        $notifier->afterMoveOrRename([['kind' => 'folder', 'oldPath' => 'C:/media/TV/Box', 'newPath' => 'C:/media/TV']], true);
        self::assertSame([], $sent->getArrayCopy(), 'Nothing is sent before the run ends.');
        $notifier->endRun();
        self::assertSame([['7', '/srv/media/TV/']], $sent->getArrayCopy(), 'Once at the run\'s end, however many changes.');

        $sent->exchangeArray([]);
        self::assertSame(['Plex'], $notifier->rescanOnRequest(['C:/media/TV/Loose.mkv']));
        self::assertSame([['7', '/srv/media/TV']], $sent->getArrayCopy(), 'A rescan a person asked for is sent.');
    }

    /**
     * A library scan that finds a file directly in a library's own folder, whose ledger names the
     * title by the file itself, asks Plex for that folder as a run's change there does, because Plex
     * reads a library scan whose path names a file as a folder it holds no item in, and neither adds
     * a new such file nor takes a gone one away (Plex 1.43.x, 782, lab guest 1515, 2026-12-18). It is
     * one library scan of the folder at the scan's end, whether the file is new or gone, never of the
     * file and never a metadata refresh.
     */
    public function testAScanThatFindsALooseFileAsksPlexForTheFolderThatHoldsIt(): void
    {
        $movies = new LibraryPath('C:/media/Movies', 'movies', 2, null, false, ['plex']);
        [$notifier, $plex] = $this->notifier([$this->connection('plex', 'plex')], $movies);
        $sent = $this->plexSections($plex, ['8' => ['/srv/media/Movies', '/srv/more/Movies']]);

        $notifier->afterScanLedger(['C:/media/Movies/Loose (2001).mkv', 'C:/media/Movies/Gone (2002).mkv', 'C:/media/Movies/Film (2003)'], 'manual');

        self::assertSame([['8', '/srv/media/Movies/Film (2003)'], ['8', '/srv/media/Movies']], $sent->getArrayCopy());
    }

    /**
     * Jellyfin and Emby are sent a library scan of a series they hold at once, and reach a loose
     * file in a library's own folder, a title they never had, and a title folder the app renamed only
     * through the whole library, so each library is sent one library scan of all its folders at the
     * end of the run, however many changes asked for it. A call outside a run is a run of its own, and
     * a rescan a person asked for is sent as it is.
     */
    public function testJellyfinAndEmbyAreSentEachHeldTitleAndOneLibraryScanOfTheirLibraryAtTheRunsEnd(): void
    {
        [$notifier, , $jellyfin] = $this->notifier(
            [$this->connection('jellyfin', 'jellyfin'), $this->connection('emby', 'emby')],
            jellyfinFolders: ['/srv/media', 'D:\\Films'],
            held: ['C:/media/Show' => 'series', 'C:/media/Old' => 'series'],
        );
        $told = new \ArrayObject();
        $jellyfin->method('notifyLibraryUpdates')->willReturnCallback(static function (string $baseUrl, string $token, array $updates) use ($told): Result {
            /** @var list<array{path: string, type: MediaServerUpdateType}> $updates */
            $told->append([$baseUrl, array_column($updates, 'path')]);

            return Result::success();
        });

        $notifier->afterCopy(['C:/media/Loose.mkv', 'C:/media/Show/S01E01.mkv']);
        self::assertSame([
            ['http://jellyfin', ['/srv/media/Show']],
            ['http://emby', ['/srv/media/Show']],
            ['http://jellyfin', ['/srv/media', 'D:\\Films']],
            ['http://emby', ['/srv/media', 'D:\\Films']],
        ], $told->getArrayCopy(), 'A call outside a run sends the library scan of the whole library when it ends.');

        $told->exchangeArray([]);
        $notifier->beginRun();
        $notifier->afterCopy(['C:/media/New Show/S01E01.mkv']);
        $notifier->afterMoveOrRename([['kind' => 'folder', 'oldPath' => 'C:/media/Old', 'newPath' => 'C:/media/Renamed']], true);
        $notifier->afterCopy(['C:/media/Show/S01E02.mkv']);
        self::assertSame([['http://jellyfin', ['/srv/media/Show']], ['http://emby', ['/srv/media/Show']]], $told->getArrayCopy(), 'Only the held series is sent during the run.');
        $notifier->endRun();
        self::assertSame([
            ['http://jellyfin', ['/srv/media/Show']],
            ['http://emby', ['/srv/media/Show']],
            ['http://jellyfin', ['/srv/media', 'D:\\Films']],
            ['http://emby', ['/srv/media', 'D:\\Films']],
        ], $told->getArrayCopy(), 'One library scan of the library for each server, once.');

        $told->exchangeArray([]);
        $notifier->rescanOnRequest(['C:/media/Loose.mkv']);
        self::assertSame([['http://jellyfin', ['/srv/media/']], ['http://emby', ['/srv/media/']]], $told->getArrayCopy());
    }

    /**
     * Jellyfin holds a movie as its video file and reaches a movie's folder only through its whole
     * library, so a change to a movie it holds is one library scan of the library at the run's end,
     * where Emby is sent the movie's folder. A folder that is gone is reached through the whole
     * library by both.
     */
    public function testJellyfinReachesAMovieAndBothReachAGoneFolderThroughTheWholeLibrary(): void
    {
        [$notifier, , $jellyfin] = $this->notifier(
            [$this->connection('jellyfin', 'jellyfin'), $this->connection('emby', 'emby')],
            libraryPath: new LibraryPath('C:/media', 'movies', 2, null, false, ['jellyfin', 'emby']),
            jellyfinFolders: ['/srv/media'],
            held: ['C:/media/Film (2001)' => 'movie'],
        );
        $told = new \ArrayObject();
        $jellyfin->method('notifyLibraryUpdates')->willReturnCallback(static function (string $baseUrl, string $token, array $updates) use ($told): Result {
            /** @var list<array{path: string, type: MediaServerUpdateType}> $updates */
            $told->append([$baseUrl, array_column($updates, 'path')]);

            return Result::success();
        });

        $notifier->afterInPlaceChange(['C:/media/Film (2001)/Film (2001).mkv']);

        self::assertSame([['http://emby', ['/srv/media/Film (2001)']], ['http://jellyfin', ['/srv/media']]], $told->getArrayCopy());
    }

    /**
     * A file an undo moved out of a season folder that its run made, which the undo then removed,
     * left a folder that is gone inside a title folder that stays. Jellyfin and Emby reach that
     * folder through the title folder, the nearest folder they hold, so each is sent one library scan
     * request of the title folder and never one of the whole library. A title folder that is gone itself is
     * still reached through the whole library.
     */
    public function testJellyfinAndEmbyReachAGoneFolderInsideATitleTheyHoldThroughTheTitleFolder(): void
    {
        $root = \App\Core\Utils\PathNormalizer::normalize($this->createTemporaryDirectory('gone-season'));
        mkdir($root . '/Show');
        $connection = static fn(string $id): Connection => new Connection(id: $id, name: ucfirst($id), type: $id, enabled: true, address: $id, port: 1, ssl: false, baseUrl: '', apiKey: 'token', webUrl: '', pathMappings: [['remote' => '/srv/media', 'local' => $root]], scanRequests: \App\Connections\Registry\ScanRequests::All);
        [$notifier, , $jellyfin] = $this->notifier(
            [$connection('jellyfin'), $connection('emby')],
            libraryPath: new LibraryPath($root, 'series', 1, null, false, ['jellyfin', 'emby']),
            jellyfinFolders: ['/srv/media'],
            held: [$root . '/Show' => 'series'],
        );
        $told = new \ArrayObject();
        $jellyfin->method('notifyLibraryUpdates')->willReturnCallback(static function (string $baseUrl, string $token, array $updates) use ($told): Result {
            /** @var list<array{path: string, type: MediaServerUpdateType}> $updates */
            $told->append([$baseUrl, array_column($updates, 'path')]);

            return Result::success();
        });

        $notifier->beginRun();
        $notifier->afterMoveOrRename([['kind' => 'file', 'oldPath' => $root . '/Show/Season 01/Show S01E17.mkv', 'newPath' => $root . '/Show/Show S01E17.mkv']], true);
        $notifier->endRun();

        self::assertSame([
            ['http://jellyfin', ['/srv/media/Show', '/srv/media/Show']],
            ['http://emby', ['/srv/media/Show', '/srv/media/Show']],
        ], $told->getArrayCopy(), 'One request for each server, naming the title folder as the folder the file left and the one it reached, and no library scan of the library.');

        $told->exchangeArray([]);
        $notifier->beginRun();
        $notifier->afterMoveOrRename([['kind' => 'folder', 'oldPath' => $root . '/Gone Show', 'newPath' => $root . '/Show']], true);
        $notifier->endRun();
        self::assertContains(['http://jellyfin', ['/srv/media']], $told->getArrayCopy(), 'A title folder that is gone is reached through the whole library.');
    }

    /**
     * The end of a large move gives its file changes a page at a time, and each server is sent exactly
     * what the whole list sends: a title folder whose files arrive over two pages is still new to
     * Jellyfin and Emby, which the run's plan answers file by file, the folder the files left is one
     * request whatever page each file was in, and a folder that held files before is sent as itself.
     */
    public function testAMoveWhoseChangesComeInPagesSendsEachServerWhatTheWholeListSends(): void
    {
        $root = \App\Core\Utils\PathNormalizer::normalize($this->createTemporaryDirectory('changes-in-pages'));
        foreach (['Show B/Season 01/b1.mkv', 'Show B/Season 01/x.mkv', 'New C/y1.mkv', 'New C/y2.mkv', 'New C/Season 02/y3.mkv', 'Renamed D/d1.mkv', 'Movie A/a.mkv', 'Show E/Season 01/e1.mkv', 'Show E/Season 01/w.mkv'] as $file) {
            @mkdir(dirname($root . '/' . $file), 0777, true);
            file_put_contents($root . '/' . $file, 'v');
        }
        $connection = static fn(string $id): Connection => new Connection(id: $id, name: ucfirst($id), type: $id, enabled: true, address: $id, port: 1, ssl: false, baseUrl: '', apiKey: 'token', webUrl: '', pathMappings: [['remote' => '/srv/media', 'local' => $root]], scanRequests: \App\Connections\Registry\ScanRequests::All);
        [$notifier, $plex, $jellyfin] = $this->notifier(
            [$connection('jellyfin'), $connection('emby'), $connection('plex')],
            libraryPath: new LibraryPath($root, 'series', 1, null, false, ['jellyfin', 'emby', 'plex']),
            jellyfinFolders: ['/srv/media'],
            held: [$root . '/Movie A' => 'series', $root . '/Show B' => 'series', $root . '/Old C' => 'series', $root . '/Old D' => 'series', $root . '/Show E' => 'series'],
        );
        $toPlex = $this->plexSections($plex, ['7' => ['/srv/media']]);
        $told = new \ArrayObject();
        $jellyfin->method('notifyLibraryUpdates')->willReturnCallback(static function (string $baseUrl, string $token, array $updates) use ($told): Result {
            /** @var list<array{path: string, type: MediaServerUpdateType}> $updates */
            $told->append([$baseUrl, array_map(static fn(array $update): string => $update['type']->value . ' ' . $update['path'], $updates)]);

            return Result::success();
        });
        $folder = ['kind' => 'folder', 'oldPath' => $root . '/Old D', 'newPath' => $root . '/Renamed D'];
        $files = [
            ['kind' => 'file', 'oldPath' => $root . '/Movie A/z.mkv', 'newPath' => $root . '/Show B/Season 01/x.mkv'],
            ['kind' => 'file', 'oldPath' => $root . '/Old C/y1.mkv', 'newPath' => $root . '/New C/y1.mkv'],
            ['kind' => 'file', 'oldPath' => $root . '/Old C/y2.mkv', 'newPath' => $root . '/New C/y2.mkv'],
            ['kind' => 'file', 'oldPath' => $root . '/Old C/y3.mkv', 'newPath' => $root . '/New C/Season 02/y3.mkv'],
            ['kind' => 'file', 'oldPath' => $root . '/Movie A/w.mkv', 'newPath' => $root . '/Show E/Season 01/w.mkv'],
        ];
        $sent = function (\App\MediaManager\PathChanges $changes) use ($notifier, $told, $toPlex): array {
            $told->exchangeArray([]);
            $toPlex->exchangeArray([]);
            $notifier->beginRun();
            $notifier->afterMoveOrRename($changes, true);
            $notifier->endRun();

            return ['jellyfin and emby' => $told->getArrayCopy(), 'plex' => $toPlex->getArrayCopy()];
        };
        $asked = [];
        $inPages = \App\MediaManager\PathChanges::inPages(
            [$folder],
            static fn(): \Generator => yield from [[$files[0], $files[1]], [$files[2], $files[3], $files[4]]],
            static function (string $path) use ($files, &$asked): bool {
                $asked[] = $path;

                return in_array($path, array_column($files, 'newPath'), true);
            },
        );

        $whole = $sent(\App\MediaManager\PathChanges::of([$folder, ...$files]));
        $paged = $sent($inPages);

        self::assertSame($whole, $paged);
        self::assertContains(['http://jellyfin', ['Modified /srv/media']], $whole['jellyfin and emby'], 'A title folder that holds only what arrived is reached through the whole library.');
        self::assertContains(['http://jellyfin', ['Deleted /srv/media/Movie A', 'Created /srv/media/Show B/Season 01', 'Created /srv/media/Show E/Season 01']], $whole['jellyfin and emby'], 'Each folder that held files before is sent as itself, in one request for every page.');
        $expected = [$root . '/New C/Season 02/y3.mkv', $root . '/New C/y1.mkv', $root . '/New C/y2.mkv'];
        foreach (['/Show B/Season 01' => 'b1.mkv', '/Show E/Season 01' => 'e1.mkv'] as $season => $before) {
            // Linux lists a folder in no order, so a file that arrived can come before the one that was there.
            foreach (new \FilesystemIterator($root . $season) as $entry) {
                self::assertInstanceOf(\SplFileInfo::class, $entry);
                $expected[] = $root . $season . '/' . $entry->getFilename();
                if ($entry->getFilename() === $before) {
                    break;
                }
            }
        }
        self::assertSame(self::sorted($expected), self::sorted($asked), 'The run is asked about each file of the folder that arrived once, and about the files of a folder that held files before up to the first of those.');
    }

    /**
     * A title folder that holds nothing but a season folder the move brought whole is new to Jellyfin
     * and Emby, because each file in it lies in the folder that came with the move, so it is reached
     * through the whole library. One that held a file before is reached through the season folder.
     */
    public function testATitleFolderHoldingOnlyAFolderTheMoveBroughtIsNewToTheServer(): void
    {
        $root = \App\Core\Utils\PathNormalizer::normalize($this->createTemporaryDirectory('brought-folder'));
        foreach (['New F/Season 01/f1.mkv', 'New F/Season 01/f2.mkv', 'Held G/g0.mkv', 'Held G/Season 01/g1.mkv', 'Old F/keep.mkv', 'Old G/keep.mkv'] as $file) {
            @mkdir(dirname($root . '/' . $file), 0777, true);
            file_put_contents($root . '/' . $file, 'v');
        }
        $connection = new Connection(id: 'jellyfin', name: 'Jellyfin', type: 'jellyfin', enabled: true, address: 'jellyfin', port: 1, ssl: false, baseUrl: '', apiKey: 'token', webUrl: '', pathMappings: [['remote' => '/srv/media', 'local' => $root]], scanRequests: \App\Connections\Registry\ScanRequests::All);
        [$notifier, , $jellyfin] = $this->notifier(
            [$connection],
            libraryPath: new LibraryPath($root, 'series', 1, null, false, ['jellyfin']),
            jellyfinFolders: ['/srv/media'],
            held: [$root . '/Old F' => 'series', $root . '/Old G' => 'series', $root . '/Held G' => 'series', $root . '/New F' => 'series'],
        );
        $told = new \ArrayObject();
        $jellyfin->method('notifyLibraryUpdates')->willReturnCallback(static function (string $baseUrl, string $token, array $updates) use ($told): Result {
            /** @var list<array{path: string, type: MediaServerUpdateType}> $updates */
            foreach ($updates as $update) {
                $told->append($update['type']->value . ' ' . $update['path']);
            }

            return Result::success();
        });

        $notifier->beginRun();
        $notifier->afterMoveOrRename([['kind' => 'folder', 'oldPath' => $root . '/Old F/Season 01', 'newPath' => $root . '/New F/Season 01']], true);
        $notifier->endRun();
        self::assertContains('Modified /srv/media', $told->getArrayCopy(), 'A title folder holding only the season folder the move brought is reached through the whole library.');

        $told->exchangeArray([]);
        $notifier->beginRun();
        $notifier->afterMoveOrRename([['kind' => 'folder', 'oldPath' => $root . '/Old G/Season 01', 'newPath' => $root . '/Held G/Season 01']], true);
        $notifier->endRun();
        self::assertNotContains('Modified /srv/media', $told->getArrayCopy(), 'A title folder that held a file before is reached through its own folders.');
    }

    /**
     * A move whose file changes come a page at a time holds a page of their events, so the requests of a
     * move of 8,000 files take about the memory of a move of 1,000, while each server is still sent one
     * request for each folder, or the one library scan of its whole library.
     */
    public function testAMoveWhoseChangesComeInPagesHoldsAPageOfThem(): void
    {
        $small = $this->peakOfAMoveInPages(1_000);
        $large = $this->peakOfAMoveInPages(8_000);

        self::assertSame($small['requests'], $large['requests']);
        self::assertNotSame([], $large['requests']);
        self::assertLessThan(512 * 1024, $large['peak'] - $small['peak'], sprintf('The run held %d KB for 1,000 changed files and %d KB for 8,000.', intdiv($small['peak'], 1024), intdiv($large['peak'], 1024)));
    }

    /**
     * Tells a run of `$count` files moved from 40 folders into 40 others, 200 changes a page, to Jellyfin.
     *
     * @return array{requests: list<string>, peak: int}
     */
    private function peakOfAMoveInPages(int $count): array
    {
        $root = \App\Core\Utils\PathNormalizer::normalize($this->createTemporaryDirectory('move-in-pages'));
        $connection = new Connection(id: 'jellyfin', name: 'Jellyfin', type: 'jellyfin', enabled: true, address: 'jellyfin', port: 1, ssl: false, baseUrl: '', apiKey: 'token', webUrl: '', pathMappings: [['remote' => '/srv/media', 'local' => $root]], scanRequests: \App\Connections\Registry\ScanRequests::All);
        // Doubles that keep nothing of each call, because a stub of PHPUnit keeps every call it answers.
        $libraryPath = new LibraryPath($root, 'series', 1, null, false, ['jellyfin']);
        $libraries = new class ($libraryPath) extends LibraryRegistry {
            public function __construct(private readonly LibraryPath $path) {}

            #[\Override]
            public function findLibraryPathForPath(string $path): LibraryPath
            {
                return $this->path;
            }
        };
        $connections = new class ($connection) extends ConnectionRegistry {
            public function __construct(private readonly Connection $connection) {}

            #[\Override]
            public function getConnections(): array
            {
                return [$this->connection];
            }

            #[\Override]
            public function getConnection(?string $id): ?Connection
            {
                return $id === $this->connection->id ? $this->connection : null;
            }

            #[\Override]
            public function buildConnectionBaseUrl(Connection $connection): string
            {
                return 'http://' . $connection->id;
            }
        };
        [$notifier, , $jellyfin] = $this->notifier([$connection], libraryRegistry: $libraries, jellyfinFolders: ['/srv/media'], connectionRegistry: $connections);
        $requests = [];
        $jellyfin->method('notifyLibraryUpdates')->willReturnCallback(static function (string $baseUrl, string $token, array $updates) use (&$requests): Result {
            /** @var list<array{path: string, type: MediaServerUpdateType}> $updates */
            foreach ($updates as $update) {
                $requests[] = $update['type']->value . ' ' . $update['path'];
            }

            return Result::success();
        });
        $pages = static function () use ($root, $count): \Generator {
            for ($first = 0; $first < $count; $first += 200) {
                $page = [];
                for ($i = $first; $i < min($count, $first + 200); $i++) {
                    $name = sprintf('/Season 01/Series %02d - S01E%04d - An Episode Title Here.mkv', $i % 40, $i);
                    $page[] = ['kind' => 'file', 'oldPath' => sprintf('%s/Old %02d', $root, $i % 40) . $name, 'newPath' => sprintf('%s/New %02d', $root, $i % 40) . $name];
                }
                yield $page;
            }
        };
        $changes = \App\MediaManager\PathChanges::inPages([], $pages, static fn(string $path): bool => true);
        gc_collect_cycles();
        $before = memory_get_usage();
        memory_reset_peak_usage();

        $notifier->beginRun();
        $notifier->afterMoveOrRename($changes, true);
        $notifier->endRun();

        return ['requests' => $requests, 'peak' => memory_get_peak_usage() - $before];
    }

    /**
     * @param list<string> $paths
     * @return list<string>
     */
    private static function sorted(array $paths): array
    {
        sort($paths);

        return $paths;
    }

    /**
     * Files Tabularr moves into another title's folder that held files before them, as the Undo of a
     * move across libraries puts episodes back, reach Jellyfin and Emby through that folder when the
     * server held the title at its last reading. A title folder that holds nothing but what arrived,
     * such as a folder made for the move, is new to the server whatever the title rows say, because a
     * title's row follows its folder, so it is reached through the whole library.
     */
    public function testFilesMovedIntoAnotherTitleFolderTheServerHoldsReachItThroughThatFolder(): void
    {
        $root = \App\Core\Utils\PathNormalizer::normalize($this->createTemporaryDirectory('into-held-title'));
        foreach (['Movie A/x.mkv', 'Show B/Season 01/b1.mkv', 'Show B/Season 01/x.mkv', 'New C/y.mkv'] as $file) {
            @mkdir(dirname($root . '/' . $file), 0777, true);
            file_put_contents($root . '/' . $file, 'v');
        }
        $connection = static fn(string $id): Connection => new Connection(id: $id, name: ucfirst($id), type: $id, enabled: true, address: $id, port: 1, ssl: false, baseUrl: '', apiKey: 'token', webUrl: '', pathMappings: [['remote' => '/srv/media', 'local' => $root]], scanRequests: \App\Connections\Registry\ScanRequests::All);
        [$notifier, , $jellyfin] = $this->notifier(
            [$connection('jellyfin'), $connection('emby')],
            libraryPath: new LibraryPath($root, 'series', 1, null, false, ['jellyfin', 'emby']),
            jellyfinFolders: ['/srv/media'],
            held: [$root . '/Movie A' => 'series', $root . '/Show B' => 'series', $root . '/New C' => 'series'],
        );
        $told = new \ArrayObject();
        $jellyfin->method('notifyLibraryUpdates')->willReturnCallback(static function (string $baseUrl, string $token, array $updates) use ($told): Result {
            /** @var list<array{path: string, type: MediaServerUpdateType}> $updates */
            $told->append([$baseUrl, array_column($updates, 'path')]);

            return Result::success();
        });

        $notifier->beginRun();
        $notifier->afterMoveOrRename([['kind' => 'file', 'oldPath' => $root . '/Movie A/z.mkv', 'newPath' => $root . '/Show B/Season 01/x.mkv']], true);
        $notifier->endRun();
        self::assertSame([
            ['http://jellyfin', ['/srv/media/Movie A', '/srv/media/Show B/Season 01']],
            ['http://emby', ['/srv/media/Movie A', '/srv/media/Show B/Season 01']],
        ], $told->getArrayCopy(), 'The folder the file left and the season folder it reached, and no library scan of the library.');

        $told->exchangeArray([]);
        $notifier->beginRun();
        $notifier->afterMoveOrRename([['kind' => 'file', 'oldPath' => $root . '/Movie A/y.mkv', 'newPath' => $root . '/New C/y.mkv']], true);
        $notifier->endRun();
        self::assertContains(['http://jellyfin', ['/srv/media']], $told->getArrayCopy(), 'A title folder that holds only what arrived is reached through the whole library.');
    }

    /**
     * A library scan that finds files another program moved into a series folder that held files
     * before them reaches Jellyfin and Emby through that folder, as a run's move does, when the
     * server held the title at its last reading. The scan names such a folder among the folders it
     * found held. A folder files went to that holds nothing but what arrived, such as a folder
     * renamed whole, is new to the server and is reached through the whole library.
     */
    public function testAScanReachesAFolderThatHeldFilesBeforeThroughThatFolder(): void
    {
        $root = \App\Core\Utils\PathNormalizer::normalize($this->createTemporaryDirectory('scan-into-held-title'));
        foreach (['Show A/Season 01/a1.mkv', 'Show B/Season 01/b1.mkv', 'Show B/Season 01/a2.mkv', 'Renamed C/c1.mkv'] as $file) {
            @mkdir(dirname($root . '/' . $file), 0777, true);
            file_put_contents($root . '/' . $file, 'v');
        }
        $connection = static fn(string $id): Connection => new Connection(id: $id, name: ucfirst($id), type: $id, enabled: true, address: $id, port: 1, ssl: false, baseUrl: '', apiKey: 'token', webUrl: '', pathMappings: [['remote' => '/srv/media', 'local' => $root]], scanRequests: \App\Connections\Registry\ScanRequests::All);
        [$notifier, , $jellyfin] = $this->notifier(
            [$connection('jellyfin'), $connection('emby')],
            libraryPath: new LibraryPath($root, 'series', 1, null, false, ['jellyfin', 'emby']),
            jellyfinFolders: ['/srv/media'],
            held: [$root . '/Show A' => 'series', $root . '/Show B' => 'series', $root . '/Renamed C' => 'series'],
        );
        $told = new \ArrayObject();
        $jellyfin->method('notifyLibraryUpdates')->willReturnCallback(static function (string $baseUrl, string $token, array $updates) use ($told): Result {
            /** @var list<array{path: string, type: MediaServerUpdateType}> $updates */
            $told->append([$baseUrl, array_column($updates, 'path')]);

            return Result::success();
        });

        $notifier->afterScanLedger([$root . '/Show B'], 'watch', [$root . '/Show A' => [$root . '/Show B']], [], [$root . '/Show B']);
        self::assertSame([
            ['http://jellyfin', ['/srv/media/Show B', '/srv/media/Show A']],
            ['http://emby', ['/srv/media/Show B', '/srv/media/Show A']],
        ], $told->getArrayCopy(), 'The series folder the files reached and the one they left, and no library scan of the library.');

        $told->exchangeArray([]);
        $notifier->afterScanLedger([$root . '/Renamed C'], 'watch', [$root . '/Gone C' => [$root . '/Renamed C']]);
        self::assertContains(['http://jellyfin', ['/srv/media']], $told->getArrayCopy(), 'A folder that holds only what arrived is reached through the whole library.');
    }

    /**
     * A change in place, such as a converted video written over its source, moves no file, so its
     * title folder is neither new nor gone, and Emby is sent a library scan of that folder whether or
     * not Tabularr has read yet that Emby holds the title. Jellyfin holds a movie as its video file
     * and reaches a movie's folder only through its whole library, so it still gets one library scan
     * of the whole library at the end of the run, while a series folder reaches it alone. A file
     * directly in the library's own folder still reaches both through the whole library.
     */
    public function testAChangeInPlaceSendsItsTitleFolderWhenTheServerHasNotBeenReadYet(): void
    {
        $root = \App\Core\Utils\PathNormalizer::normalize($this->createTemporaryDirectory('in-place-unread'));
        foreach (['Film (2001)/Film (2001).mkv', 'Loose.mkv'] as $file) {
            @mkdir(dirname($root . '/' . $file), 0777, true);
            file_put_contents($root . '/' . $file, 'v');
        }
        $connection = static fn(string $id): Connection => new Connection(id: $id, name: ucfirst($id), type: $id, enabled: true, address: $id, port: 1, ssl: false, baseUrl: '', apiKey: 'token', webUrl: '', pathMappings: [['remote' => '/srv/media', 'local' => $root]], scanRequests: \App\Connections\Registry\ScanRequests::All);
        $told = new \ArrayObject();
        $tell = static function (string $baseUrl, string $token, array $updates) use ($told): Result {
            /** @var list<array{path: string, type: MediaServerUpdateType}> $updates */
            $told->append([$baseUrl, array_column($updates, 'path')]);

            return Result::success();
        };

        [$notifier, , $jellyfin] = $this->notifier(
            [$connection('jellyfin'), $connection('emby')],
            libraryPath: new LibraryPath($root, 'movie', 1, null, false, ['jellyfin', 'emby']),
            jellyfinFolders: ['/srv/media'],
        );
        $jellyfin->method('notifyLibraryUpdates')->willReturnCallback($tell);
        $notifier->beginRun();
        $notifier->afterInPlaceChange([$root . '/Film (2001)/Film (2001).mkv']);
        $notifier->endRun();
        self::assertSame([
            ['http://emby', ['/srv/media/Film (2001)']],
            ['http://jellyfin', ['/srv/media']],
        ], $told->getArrayCopy(), 'Emby is sent the movie folder, and Jellyfin, which reaches a movie folder only through its whole library, the library at the end of the run.');

        $told->exchangeArray([]);
        $notifier->beginRun();
        $notifier->afterInPlaceChange([$root . '/Loose.mkv']);
        $notifier->endRun();
        self::assertSame([
            ['http://jellyfin', ['/srv/media']],
            ['http://emby', ['/srv/media']],
        ], $told->getArrayCopy(), "A file directly in the library's own folder reaches both through the whole library.");

        [$notifier, , $jellyfin] = $this->notifier(
            [$connection('jellyfin'), $connection('emby')],
            libraryPath: new LibraryPath($root, 'series', 1, null, false, ['jellyfin', 'emby']),
            jellyfinFolders: ['/srv/media'],
        );
        $told->exchangeArray([]);
        $jellyfin->method('notifyLibraryUpdates')->willReturnCallback($tell);
        $notifier->beginRun();
        $notifier->afterInPlaceChange([$root . '/Film (2001)/Film (2001).mkv']);
        $notifier->endRun();
        self::assertSame([
            ['http://jellyfin', ['/srv/media/Film (2001)']],
            ['http://emby', ['/srv/media/Film (2001)']],
        ], $told->getArrayCopy(), 'A series folder reaches both alone.');
    }

    /**
     * A follow-up read that finds more titles than the cap waiting is a run of its own, so past 25
     * title folders Plex is sent one library scan of the section in place of the rest.
     */
    public function testAFollowUpReadPastTheCapIsOneLibraryScanOfTheSection(): void
    {
        [$notifier, $plex] = $this->notifier([$this->connection('plex', 'plex')]);
        $sent = $this->plexSections($plex, ['7' => ['/srv/media']]);

        $notifier->rescanTitlesFor('plex', self::titles('Show', 30));

        self::assertCount(\App\Config\SettingsRegistry::MEDIA_SERVER_NOTIFY_STORM_CAP + 1, $sent->getArrayCopy());
        self::assertSame(['7', self::WHOLE_SECTION], $sent->getArrayCopy()[\App\Config\SettingsRegistry::MEDIA_SERVER_NOTIFY_STORM_CAP]);
    }

    /**
     * A folder the app moved or renamed, as Rename Title Folders to Match Media Manager reports one
     * Sonarr moved for it, takes the time of now with every folder inside it before its library scan,
     * because Plex reads the subtitles beside its videos again only then. A Plex connection with
     * Allow Setting Folder Times off leaves the times, and so does a file move.
     */
    public function testAFolderTheAppMovedTakesTheTimeOfNowBeforeItsLibraryScan(): void
    {
        $times = $this->folderTimesSpy();
        [$notifier, $plex] = $this->notifier([$this->connection('plex', 'plex')], folderTimes: $times);
        $sent = $this->plexSections($plex, ['7' => ['/srv/media/TV']]);

        $notifier->afterMoveOrRename([
            ['kind' => 'folder', 'oldPath' => 'C:/media/TV/Old', 'newPath' => 'C:/media/TV/New'],
            ['kind' => 'file', 'oldPath' => 'C:/media/TV/Show/a.mkv', 'newPath' => 'C:/media/TV/Show/b.mkv'],
        ], true);

        self::assertSame(['C:/media/TV/New'], $times->set);
        self::assertSame([['7', '/srv/media/TV/New'], ['7', '/srv/media/TV/Show']], $sent->getArrayCopy());

        $off = $this->folderTimesSpy();
        $plexOff = new Connection('plex', 'Plex', 'plex', true, 'plex', 1, false, '', 'token', '', [['remote' => '/srv/media', 'local' => 'C:/media']], \App\Connections\Registry\ScanRequests::All, folderTimes: false);
        [$notifierOff, $plexClient] = $this->notifier([$plexOff], folderTimes: $off);
        $this->plexSections($plexClient, ['7' => ['/srv/media/TV']]);
        $notifierOff->afterMoveOrRename([['kind' => 'folder', 'oldPath' => 'C:/media/TV/Old', 'newPath' => 'C:/media/TV/New']], true);
        self::assertSame([], $off->set, 'Allow Setting Folder Times is off.');
    }

    /** A folder whose time cannot be set is named in a warning, and its library scan is sent all the same. */
    public function testAFolderWhoseTimeCannotBeSetIsStillSentItsLibraryScan(): void
    {
        $times = $this->folderTimesSpy(refuse: true);
        [$notifier, $plex] = $this->notifier([$this->connection('plex', 'plex')], folderTimes: $times);
        $sent = $this->plexSections($plex, ['7' => ['/srv/media/TV']]);

        $notifier->afterMoveOrRename([['kind' => 'folder', 'oldPath' => 'C:/media/TV/Old', 'newPath' => 'C:/media/TV/New']], true);

        self::assertSame([['7', '/srv/media/TV/New']], $sent->getArrayCopy());
        self::assertSame(
            ['The modified time of C:/media/TV/New was not set, because the folder did not allow it. Plex is sent a metadata refresh of the title once it lists the title at its new folder, so it reads the subtitle files beside the moved videos again.'],
            $this->spyLogger->messagesAt(LogLevel::Warning),
        );
    }

    /**
     * Where no Plex connection on the path has Allow Setting Folder Times on, or the time cannot be
     * set, the moved folder keeps its old time, and Plex reads the subtitle files beside the moved
     * videos again only through a metadata refresh. So once the run's library scans are sent, Plex
     * gets one metadata refresh of that title alone, by the rating key Tabularr holds, after one read
     * of the item finds its files away from the folder they left. Never of a library.
     */
    public function testAMovedFolderWhoseTimeWasNotSetGetsAMetadataRefreshOfItsTitleAlone(): void
    {
        foreach (['off' => false, 'refused' => true] as $case => $refuse) {
            $this->spyLogger = new SpyLogger();
            $connection = $refuse
                ? $this->connection('plex', 'plex')
                : new Connection('plex', 'Plex', 'plex', true, 'plex', 1, false, '', 'token', '', [['remote' => '/srv/media', 'local' => 'C:/media']], \App\Connections\Registry\ScanRequests::All, folderTimes: false);
            [$notifier, $plex] = $this->notifier([$connection], folderTimes: $this->folderTimesSpy($refuse), items: ['C:/media/TV/Old' => ['41']]);
            $sent = $this->plexSections($plex, ['7' => ['/srv/media/TV']]);
            $calls = [];
            $plex->method('getMetadata')->willReturnCallback(static function (string $baseUrl, string $token, int $ratingKey) use (&$calls, $sent): Result {
                $calls[] = 'read ' . $ratingKey . ' after ' . count($sent);

                return Result::successWithArray(['type' => 'movie', 'Media' => [['Part' => [['file' => (count($calls) === 1 ? '/srv/media/TV/Old' : '/srv/media/TV/New') . '/a.mkv']]]]]);
            });
            $plex->method('refreshItem')->willReturnCallback(static function (string $baseUrl, string $token, string $ratingKey) use (&$calls): Result {
                $calls[] = 'refresh ' . $ratingKey;

                return Result::successWithBool(true);
            });

            $notifier->afterMoveOrRename([['kind' => 'folder', 'oldPath' => 'C:/media/TV/Old', 'newPath' => 'C:/media/TV/New']], true);

            self::assertSame([['7', '/srv/media/TV/New']], $sent->getArrayCopy(), $case);
            self::assertSame(['read 41 after 1', 'read 41 after 1', 'refresh 41'], $calls, $case . ': after the library scan, once Plex lists the title at its new folder.');
        }
    }

    /**
     * A run stopped after it renamed a title folder whole owes Plex what the finished run sends for it: the
     * folder's modified time set before the library scan where the Plex connection allows it, and otherwise a
     * metadata refresh of that one title by its rating key once Plex lists the title at its new folder, because
     * Plex reads the subtitle files beside the videos again only then. Never a whole-library request.
     */
    public function testAStoppedRunThatRenamedATitleFolderWholeSetsItsTimeOrRefreshesItsTitleAlone(): void
    {
        foreach (['allowed' => true, 'off' => false] as $case => $allowed) {
            $this->spyLogger = new SpyLogger();
            $times = $this->folderTimesSpy();
            $connection = $allowed
                ? $this->connection('plex', 'plex')
                : new Connection('plex', 'Plex', 'plex', true, 'plex', 1, false, '', 'token', '', [['remote' => '/srv/media', 'local' => 'C:/media']], \App\Connections\Registry\ScanRequests::All, folderTimes: false);
            $canceledSent = [];
            [$canceled, $canceledPlex] = $this->notifier([$connection], folderTimes: $times, items: ['C:/media/TV/Old' => ['41']]);
            $this->plexSections($canceledPlex, ['7' => ['/srv/media/TV']]);
            $canceled->beginRun();
            $canceled->runAsksConnections(true);
            $canceled->movingFiles('C:/media/TV/Old', 'C:/media/TV/New', true, false);
            unset($canceled, $canceledPlex);
            self::assertSame([], $times->set, $case . ': nothing is set before the run is stopped');

            [$runner, $plex] = $this->notifier([$connection], folderTimes: $times, items: ['C:/media/TV/Old' => ['41']]);
            $sent = $this->plexSections($plex, ['7' => ['/srv/media/TV']]);
            $calls = [];
            // Plex lists the title at its new folder only once it was sent the library scan of that folder.
            $plex->method('getMetadata')->willReturnCallback(static function (string $baseUrl, string $token, int $ratingKey) use (&$calls, $sent): Result {
                $calls[] = 'read ' . $ratingKey;
                $folder = in_array(['7', '/srv/media/TV/New'], $sent->getArrayCopy(), true) ? 'New' : 'Old';

                return Result::successWithArray(['type' => 'movie', 'Media' => [['Part' => [['file' => '/srv/media/TV/' . $folder . '/a.mkv']]]]]);
            });
            $plex->method('refreshItem')->willReturnCallback(static function (string $baseUrl, string $token, string $ratingKey) use (&$calls): Result {
                $calls[] = 'refresh ' . $ratingKey;

                return Result::successWithBool(true);
            });

            $this->sendWhatStoppedRunsOwed($runner);

            self::assertContains(['7', '/srv/media/TV/New'], $sent->getArrayCopy(), $case . ': the library scan of the new folder');
            self::assertNotContains(['7', self::WHOLE_SECTION], $sent->getArrayCopy(), $case);
            if ($allowed) {
                self::assertSame(['C:/media/TV/New'], $times->set, 'the new folder takes the time of now before the library scan');
                self::assertNotContains('refresh 41', $calls);
            } else {
                self::assertSame([], $times->set, 'the folder keeps its time while the connection does not allow setting it');
                self::assertContains('refresh 41', $calls, 'the one title gets a metadata refresh by its rating key');
            }
        }
    }

    /**
     * A run whose moved titles wait for Plex to list them at their new folders before their metadata
     * refreshes says, once and before the first wait, how many moved titles wait and for which app,
     * so the task's card names the run's own count rather than the folder of its first title.
     */
    public function testARunSaysHowManyMovedTitlesWaitForPlexBeforeTheFirstWait(): void
    {
        $connection = new Connection('plex', 'Lab Plex', 'plex', true, 'plex', 1, false, '', 'token', '', [['remote' => '/srv/media', 'local' => 'C:/media']], \App\Connections\Registry\ScanRequests::All, folderTimes: false);
        [$notifier, $plex] = $this->notifier([$connection], folderTimes: $this->folderTimesSpy(), items: ['C:/media/TV/Old 1' => ['41'], 'C:/media/TV/Old 2' => ['42'], 'C:/media/TV/Old 3' => ['43']]);
        $this->plexSections($plex, ['7' => ['/srv/media/TV']]);
        $calls = [];
        $plex->method('getMetadata')->willReturnCallback(static function (string $baseUrl, string $token, int $ratingKey) use (&$calls): Result {
            $calls[] = 'read ' . $ratingKey;

            return Result::successWithArray(['type' => 'movie', 'Media' => [['Part' => [['file' => '/srv/media/TV/New ' . ($ratingKey - 40) . '/a.mkv']]]]]);
        });
        $plex->method('refreshItem')->willReturn(Result::successWithBool(true));

        $notifier->beginRun();
        for ($i = 1; $i <= 3; $i++) {
            $notifier->afterMoveOrRename([['kind' => 'folder', 'oldPath' => 'C:/media/TV/Old ' . $i, 'newPath' => 'C:/media/TV/New ' . $i]], true);
        }
        self::assertSame([], $calls, 'The metadata refreshes wait for the end of the run.');
        $notifier->endRun(static function (int $titles, string $app) use (&$calls): void {
            $calls[] = 'wait ' . $titles . ' ' . $app;
        });

        self::assertSame(['wait 3 Plex', 'read 41', 'read 42', 'read 43'], $calls);
    }

    /** A run whose end owes no title a wait for Plex to list it says nothing of a wait. */
    public function testARunWithNoMovedTitleToWaitForSaysNothingOfAWait(): void
    {
        [$notifier, $plex] = $this->notifier([$this->connection('plex', 'plex')], folderTimes: $this->folderTimesSpy(), items: ['C:/media/TV/Old' => ['41']]);
        $this->plexSections($plex, ['7' => ['/srv/media/TV']]);
        $waits = [];

        $notifier->beginRun();
        $notifier->afterMoveOrRename([['kind' => 'folder', 'oldPath' => 'C:/media/TV/Old', 'newPath' => 'C:/media/TV/New']], true);
        $notifier->endRun(static function (int $titles, string $app) use (&$waits): void {
            $waits[] = $titles;
        });

        self::assertSame([], $waits);
    }

    /** A folder whose time was set, and a file moved into a folder of its own, need no metadata refresh. */
    public function testAMovedFolderWhoseTimeWasSetGetsNoMetadataRefresh(): void
    {
        [$notifier, $plex] = $this->notifier([$this->connection('plex', 'plex')], folderTimes: $this->folderTimesSpy(), items: ['C:/media/TV/Old' => ['41'], 'C:/media/TV/Show' => ['42']]);
        $this->plexSections($plex, ['7' => ['/srv/media/TV']]);
        $plex->expects(self::never())->method('refreshItem');
        $plex->expects(self::never())->method('getMetadata');

        $notifier->afterMoveOrRename([
            ['kind' => 'folder', 'oldPath' => 'C:/media/TV/Old', 'newPath' => 'C:/media/TV/New'],
            ['kind' => 'file', 'oldPath' => 'C:/media/TV/Show/a.mkv', 'newPath' => 'C:/media/TV/Show/Season 01/a.mkv'],
        ], true);
    }

    /** A folder Sonarr or Radarr renamed on its own reaches Plex only from a library scan's ledger, and keeps its time. */
    public function testAFolderALibraryScanFoundMovedKeepsItsTime(): void
    {
        $times = $this->folderTimesSpy();
        [$notifier, $plex] = $this->notifier([$this->connection('plex', 'plex')], folderTimes: $times, items: ['C:/media/TV/Old' => ['41'], 'C:/media/TV/New' => ['41']]);
        $sent = $this->plexSections($plex, ['7' => ['/srv/media/TV']]);
        $plex->expects(self::never())->method('refreshItem');

        $notifier->afterScanLedger(['C:/media/TV/New'], 'watch', ['C:/media/TV/Old' => ['C:/media/TV/New']]);

        self::assertSame([], $times->set);
        self::assertSame([['7', '/srv/media/TV/New']], $sent->getArrayCopy());
    }

    /**
     * In a run, each title folder is sent one library scan however many batches name it, and past
     * 25 folders the run sends one library scan of the whole section at its end in place of the rest.
     */
    public function testARunSendsEachTitleOnceAndPastTheCapOneLibraryScanOfTheSection(): void
    {
        [$notifier, $plex] = $this->notifier([$this->connection('plex', 'plex')]);
        $sent = $this->plexSections($plex, ['7' => ['/srv/media/TV']]);

        $notifier->beginRun();
        $notifier->afterCopy(['C:/media/TV/Show 1/Season 01/a.mkv']);
        $notifier->afterCopy(['C:/media/TV/Show 1/Season 02/b.mkv']);
        for ($i = 2; $i <= 30; $i++) {
            $notifier->afterCopy(['C:/media/TV/Show ' . $i . '/c.mkv']);
        }
        self::assertCount(\App\Config\SettingsRegistry::MEDIA_SERVER_NOTIFY_STORM_CAP, $sent->getArrayCopy());
        self::assertSame(['7', '/srv/media/TV/Show 1'], $sent->getArrayCopy()[0]);
        $notifier->endRun();

        self::assertCount(\App\Config\SettingsRegistry::MEDIA_SERVER_NOTIFY_STORM_CAP + 1, $sent->getArrayCopy());
        self::assertSame(['7', self::WHOLE_SECTION], $sent->getArrayCopy()[\App\Config\SettingsRegistry::MEDIA_SERVER_NOTIFY_STORM_CAP]);
        self::assertCount(1, array_filter($this->spyLogger->messagesAt(LogLevel::Info), static fn(string $line): bool => str_contains($line, 'more than 25 folders')));
    }

    /**
     * A library scan that finds files gone asks Plex for a library scan of each title's folder, once
     * per title however many of its files went, as it asks for a file the scan finds added. A title
     * folder that went whole is asked for by its own path, which Plex reads as gone and takes its
     * items away. Never a metadata refresh.
     */
    public function testAScanThatFindsFilesGoneAsksForEachTitlesFolderOnce(): void
    {
        [$notifier, $plex] = $this->notifier([$this->connection('plex', 'plex')], copies: $this->copies([]));
        $sent = $this->plexSections($plex, ['7' => ['/srv/media']]);

        $notifier->afterScanLedger([], 'manual', goneFiles: [
            'C:/media/TV/Show/Season 01/a.mkv',
            'C:/media/TV/Show/Season 02/b.mkv',
            'C:/media/TV/Show/c.mkv',
            'C:/media/TV/Gone Show/Season 01/d.mkv',
        ]);

        self::assertSame([['7', '/srv/media/TV/Show'], ['7', '/srv/media/TV/Gone Show']], $sent->getArrayCopy());
    }

    /** A title the scan found both changed and short of a file is asked for once. */
    public function testATitleThatGainedAndLostFilesIsAskedForOnce(): void
    {
        [$notifier, $plex] = $this->notifier([$this->connection('plex', 'plex')]);
        $sent = $this->plexSections($plex, ['7' => ['/srv/media']]);

        $notifier->afterScanLedger(['C:/media/TV/Show'], 'manual', goneFiles: ['C:/media/TV/Show/Season 01/a.mkv']);

        self::assertSame([['7', '/srv/media/TV/Show']], $sent->getArrayCopy());
    }

    /**
     * A title the scan's ledger names for another reason, such as a read Read Missing MediaInfo left
     * owed, whose folder went whole with its files is told as the folder its files left, as a title
     * the ledger does not name is, so Plex is sent one library scan of that folder and stops listing
     * the title. Never a metadata refresh.
     */
    public function testALedgerTitleWhoseFolderWentWithItsFilesIsAskedForAsGone(): void
    {
        $root = \App\Core\Utils\PathNormalizer::normalize($this->createTemporaryDirectory('gone-album'));
        mkdir($root . '/Artist');
        $plexConnection = new Connection(id: 'plex', name: 'Plex', type: 'plex', enabled: true, address: 'plex', port: 1, ssl: false, baseUrl: '', apiKey: 'token', webUrl: '', pathMappings: [['remote' => '/srv/music', 'local' => $root]], scanRequests: \App\Connections\Registry\ScanRequests::All);
        [$notifier, $plex] = $this->notifier(
            [$plexConnection],
            libraryPath: new LibraryPath($root, 'music', 2, null, false, ['plex']),
            copies: $this->copies([]),
        );
        $sent = $this->plexSections($plex, ['22' => ['/srv/music']]);
        $album = $root . '/Artist/Album (2001)';

        $notifier->afterScanLedger([$album], 'manual', goneFiles: [$album . '/01 - Song 1.flac', $album . '/02 - Song 2.flac']);

        self::assertSame([['22', '/srv/music/Artist/Album (2001)']], $sent->getArrayCopy());
    }

    /** A file gone from a library's own folder is one library scan of that folder, as a loose file added is. */
    public function testAScanThatFindsALooseFileGoneAsksPlexForTheFolderThatHeldIt(): void
    {
        $movies = new LibraryPath('C:/media/Movies', 'movies', 2, null, false, ['plex']);
        [$notifier, $plex] = $this->notifier([$this->connection('plex', 'plex')], $movies, copies: $this->copies([]));
        $sent = $this->plexSections($plex, ['8' => ['/srv/media/Movies', '/srv/more/Movies']]);

        $notifier->afterScanLedger([], 'manual', goneFiles: ['C:/media/Movies/Gone (2002).mkv', 'C:/media/Movies/Film (2003)/Film (2003).mkv']);

        self::assertSame([['8', '/srv/media/Movies/Film (2003)'], ['8', '/srv/media/Movies']], $sent->getArrayCopy());
    }

    /** Titles that lost files count toward the cap with the titles that gained them, and past it nothing is sent, as for files added. */
    public function testGoneTitlesCountTowardTheScanCap(): void
    {
        [$notifier, $plex] = $this->notifier([$this->connection('plex', 'plex')], copies: $this->copies([]));
        $sent = $this->plexSections($plex, ['7' => ['/srv/media']]);
        $gone = array_map(static fn(int $n): string => 'C:/media/Show-' . $n . '/a.mkv', range(1, SettingsRegistry::MEDIA_SERVER_NOTIFY_STORM_CAP));

        $notifier->afterScanLedger(['C:/media/New'], 'manual', goneFiles: $gone);

        self::assertSame([], $sent->getArrayCopy());
    }

    public function testADryRunSendsNothingForGoneFiles(): void
    {
        [$notifier, $plex] = $this->notifier([$this->connection('plex', 'plex')], dryRun: true);
        $sent = $this->plexSections($plex, ['7' => ['/srv/media']]);

        $notifier->afterScanLedger([], 'manual', goneFiles: ['C:/media/Show/a.mkv']);

        self::assertSame([], $sent->getArrayCopy());
    }

    private function folderTimesSpy(bool $refuse = false): \Tests\Support\Files\RecordingFolderTimes
    {
        return new \Tests\Support\Files\RecordingFolderTimes($refuse);
    }
}
