<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Notify;

use App\Config\Model\Library;
use App\Config\Model\LibraryKind;
use App\Config\Model\LibraryPath;
use App\Config\Registry\LibraryRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;
use App\Library\Paths\TitlePathResolver;
use App\MediaServer\Notify\MediaServerNotifyOptionsResolver;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLibraryRegistry;

final class MediaServerNotifyOptionsResolverTest extends TestCase
{
    public function testEveryChoiceControlsAvailabilityForACoveringConnection(): void
    {
        foreach (\App\Connections\Registry\ScanRequests::cases() as $choice) {
            $connection = new Connection('server', 'Server', 'jellyfin', true, 'host', 1, false, '', 'key', '', scanRequests: $choice);
            $resolver = $this->resolver([$connection], static fn(string $candidate): LibraryPath => new LibraryPath('/media', 'series', 1, null, false, ['server']));
            $answer = $resolver->resolve(['/media/Show/episode.mkv']);
            self::assertSame($choice->includesAppChanges() ? ['Server'] : [], $answer['names']);
            if ($choice === \App\Connections\Registry\ScanRequests::Off) {
                self::assertStringContainsString(NameMark::fromStars('*Scan Requests*'), $answer['reason']);
                self::assertStringContainsString(NameMark::of(SettingsPath::Connections->value), $answer['reason']);
            }
        }
    }

    private function connection(string $id, string $type, bool $notify = true): Connection
    {
        return new Connection($id, $id, $type, true, 'host', 1, false, '', 'key', '', [], scanRequests: $notify ? \App\Connections\Registry\ScanRequests::App : \App\Connections\Registry\ScanRequests::Off);
    }

    /**
     * @param list<Connection> $connections
     * @param callable(string): ?LibraryPath $match
     */
    private function resolver(array $connections, callable $match): MediaServerNotifyOptionsResolver
    {
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getConnections')->willReturn($connections);
        $libraries = self::createStub(LibraryRegistry::class);
        $libraries->method('findLibraryPathForPath')->willReturnCallback($match);
        $titles = self::createStub(TitlePathResolver::class);
        $titles->method('getTitlePath')->willReturnCallback(
            static fn(string $path): string => dirname($path),
        );

        return new MediaServerNotifyOptionsResolver($libraries, $registry, $titles);
    }

    /**
     * A work folder is never refreshed on a media server. Its entry here names a media
     * server, so only its kind can turn the option off.
     */
    public function testAWorkFolderSelectionOffersNoMediaServerUpdate(): void
    {
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getConnections')->willReturn([$this->connection('plex-main', 'plex')]);
        $titles = self::createStub(TitlePathResolver::class);
        $titles->method('getTitlePath')->willReturnCallback(static fn(string $path): string => dirname($path));
        $libraries = FixedLibraryRegistry::of([
            new Library('downloads', 'Downloads', '', [new LibraryPath('/downloads', 'series', 1, null, false, ['plex-main'])], LibraryKind::WorkFolder),
        ]);

        $result = (new MediaServerNotifyOptionsResolver($libraries, $registry, $titles))->resolve(['/downloads/Show/episode.mkv']);

        self::assertSame([], $result['names']);
        self::assertSame(NameMark::fromStars('*Work folder* files are in no media server library, so there is nothing to update.'), $result['reason']);
    }

    public function testOneAvailableServerIsNamed(): void
    {
        $path = new LibraryPath('/media', 'series', 1, null, false, ['plex-main']);
        $result = $this->resolver(
            [$this->connection('plex-main', 'plex')],
            static fn(string $candidate): LibraryPath => $path,
        )->resolve(['/media/Show/episode.mkv']);

        self::assertSame(['names' => ['plex-main'], 'reason' => ''], $result);
    }

    public function testEverySelectedPathMustHaveANotifyEnabledTarget(): void
    {
        $enabled = new LibraryPath('/media/a', 'series', 1, null, false, ['plex-main']);
        $disabled = new LibraryPath('/media/b', 'series', 1, null, false, []);
        $result = $this->resolver(
            [$this->connection('plex-main', 'plex')],
            static fn(string $candidate): LibraryPath => str_contains($candidate, '/b') ? $disabled : $enabled,
        )->resolve(['/media/a/one.mkv', '/media/b/two.mkv']);

        self::assertSame(
            [
                'names'  => [],
                'reason'  => 'No media server is selected for the library path this selection is in '
                    . '(' . NameMark::of(SettingsPath::Libraries->value) . ').',
            ],
            $result,
        );
    }

    /**
     * Every unavailable answer names its own cause, and they are not interchangeable:
     * "you have no media server" sends the reader to Connections to add one, "none of them
     * is set to be notified" sends them to a checkbox on a connection they already have,
     * and "this library path names none" sends them to Libraries. A single
     * generic sentence for all three would be a dead end wearing a tooltip.
     */
    public function testNoConnectionAtAllAndNoNotifyingConnectionAreDifferentSentences(): void
    {
        $path = new LibraryPath('/media', 'series', 1, null, false, ['plex-main']);

        $noneAtAll = $this->resolver([], static fn(string $candidate): LibraryPath => $path)
            ->resolve(['/media/Show/episode.mkv']);
        $notNotifying = $this->resolver(
            [$this->connection('plex-main', 'plex', notify: false)],
            static fn(string $candidate): LibraryPath => $path,
        )->resolve(['/media/Show/episode.mkv']);

        self::assertSame([], $noneAtAll['names']);
        self::assertSame([], $notNotifying['names']);
        self::assertStringContainsString('No media server connection is configured', $noneAtAll['reason']);
        self::assertStringContainsString(NameMark::fromStars('*Scan Requests*'), $notNotifying['reason']);
        self::assertNotSame($noneAtAll['reason'], $notNotifying['reason']);
    }

    /** A path that names a server set to Off says so about that path, not about every connection. */
    public function testAPathWhoseNamedServerIsNotToldNamesThePath(): void
    {
        $path = new LibraryPath('/media', 'series', 1, null, false, ['plex-main']);
        $result = $this->resolver(
            [$this->connection('plex-main', 'plex', notify: false), $this->connection('emby-main', 'emby')],
            static fn(string $candidate): LibraryPath => $path,
        )->resolve(['/media/Show/episode.mkv']);

        self::assertSame([], $result['names']);
        self::assertSame(
            NameMark::fromStars('None of the media servers chosen under *Media Servers* in the settings of this selection\'s library path ')
            . NameMark::fromStars('has *Scan Requests* set to Tabularr\'s Changes or All Changes (') . NameMark::of(SettingsPath::Connections->value) . ').',
            $result['reason'],
        );
    }

    /**
     * Each reason about the selection's library path is a whole sentence that says where the
     * media servers are chosen, the Media Servers field of the library path's settings, so a
     * reader who has never seen that field finds it.
     */
    public function testEachReasonAboutTheLibraryPathSaysWhereItsMediaServersAreChosen(): void
    {
        $off = new Connection('plex-off', 'Plex', 'plex', false, 'host', 1, false, '', 'key', '', [], \App\Connections\Registry\ScanRequests::All);
        $reasons = [
            $this->resolver([$this->connection('emby-main', 'emby')], static fn(string $path): LibraryPath => new LibraryPath('/media', 'movie', 1, null, false, ['gone']))->resolve(['/media/Film/file.mkv'])['reason'],
            $this->resolver([$off], static fn(string $path): LibraryPath => new LibraryPath('/media', 'movie', 1, null, false, ['plex-off']))->resolve(['/media/Film/file.mkv'])['reason'],
        ];

        self::assertSame([
            NameMark::fromStars('No media server that is set up in Tabularr is chosen under *Media Servers* in the settings of this selection\'s library path (')
                . NameMark::of(SettingsPath::Libraries->value) . ').',
            NameMark::fromStars('Every media server chosen under *Media Servers* in the settings of this selection\'s library path is disabled or not set up completely (')
                . NameMark::of(SettingsPath::Connections->value) . ').',
        ], $reasons);
        foreach ($reasons as $reason) {
            self::assertStringNotContainsString(' names ', $reason);
        }
    }

    /** A path no library covers is its own cause, and not "you have no media server". */
    public function testAPathOutsideEveryLibraryNamesThatRatherThanTheConnections(): void
    {
        $result = $this->resolver(
            [$this->connection('plex-main', 'plex')],
            static fn(string $candidate): ?LibraryPath => null,
        )->resolve(['/elsewhere/Show/episode.mkv']);

        self::assertSame([], $result['names']);
        self::assertStringContainsString('not inside a configured library path', $result['reason']);
    }

    /** An available answer carries no sentence. `reason` is empty exactly when a server is named. */
    public function testAnAvailableAnswerCarriesNoReason(): void
    {
        $path = new LibraryPath('/media', 'series', 1, null, false, ['plex-main']);
        $result = $this->resolver(
            [$this->connection('plex-main', 'plex')],
            static fn(string $candidate): LibraryPath => $path,
        )->resolve(['/media/Show/episode.mkv']);

        self::assertNotSame([], $result['names']);
        self::assertSame('', $result['reason']);
    }

    public function testThePathsListExcludesUnselectedConnections(): void
    {
        $path = new LibraryPath('/media', 'series', 1, null, false, ['emby-main']);
        $result = $this->resolver(
            [
                $this->connection('plex-main', 'plex'),
                $this->connection('emby-main', 'emby'),
            ],
            static fn(string $candidate): LibraryPath => $path,
        )->resolve(['/media/Show/episode.mkv']);

        self::assertSame(['names' => ['emby-main'], 'reason' => ''], $result);
    }

    public function testEveryAvailableServerIsNamed(): void
    {
        $path = new LibraryPath('/media', 'series', 1, null, false, ['jellyfin-main', 'plex-main']);
        $result = $this->resolver(
            [
                $this->connection('plex-main', 'plex'),
                $this->connection('jellyfin-main', 'jellyfin'),
            ],
            static fn(string $candidate): LibraryPath => $path,
        )->resolve(['/media/Show/episode.mkv']);

        self::assertSame(['names' => ['plex-main', 'jellyfin-main'], 'reason' => ''], $result);
    }

    /** An unusable server leaves later usable notification targets available. */
    public function testAnUnusableConnectionDoesNotHideALaterNotifyingServer(): void
    {
        $disabled = new Connection('disabled', 'Disabled', 'plex', false, 'host', 1, false, '', 'key', '', [], \App\Connections\Registry\ScanRequests::All);
        $answer = $this->resolver([$disabled, $this->connection('emby', 'emby')], static fn(string $path): LibraryPath => new LibraryPath('/media', 'movie', 1, null, false, ['disabled', 'emby']))->resolve(['/media/Film/file.mkv']);
        self::assertSame(['names' => ['emby'], 'reason' => ''], $answer);
    }

    /** An unavailable selection identifies unusable connections as its cause. */
    public function testASelectionWithOnlyUnusableServersExplainsTheConnectionState(): void
    {
        $disabled = new Connection('disabled', 'Disabled', 'plex', false, 'host', 1, false, '', 'key', '', [], \App\Connections\Registry\ScanRequests::All);
        $answer = $this->resolver([$disabled], static fn(string $path): LibraryPath => new LibraryPath('/media', 'movie', 1, null, false, ['disabled']))->resolve(['/media/Film/file.mkv']);
        self::assertSame([], $answer['names']);
        self::assertStringContainsString('is disabled or not set up completely', $answer['reason']);
    }

    /** A selection retains its file path when title resolution supplies no path. */
    public function testAFilePathRemainsResolvableWhenItsTitlePathIsUnknown(): void
    {
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getConnections')->willReturn([$this->connection('plex', 'plex')]);
        $libraries = $this->createMock(LibraryRegistry::class);
        $libraries->expects(self::once())->method('findLibraryPathForPath')->with('/media/Film/file.mkv')->willReturn(new LibraryPath('/media', 'movie', 1, null, false, ['plex']));
        $titles = self::createStub(TitlePathResolver::class);
        $titles->method('getTitlePath')->willReturn('');
        $answer = (new MediaServerNotifyOptionsResolver($libraries, $registry, $titles))->resolve(['/media/Film/file.mkv']);
        self::assertNotSame([], $answer['names']);
    }
}
