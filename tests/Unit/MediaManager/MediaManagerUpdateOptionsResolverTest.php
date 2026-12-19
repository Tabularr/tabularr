<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager;

use App\Config\Model\MediaKind;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Registry\ConnectionTypes;
use App\Connections\Registry\ScanRequests;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;
use App\Kernel\Definitions\ConnectionsDefinitions;
use App\Library\Paths\TitlePathResolver;
use App\MediaManager\MediaManagerFileRenamer;
use App\MediaManager\MediaManagerFileRenamers;
use App\MediaManager\MediaManagerPathContext;
use App\MediaManager\MediaManagerPathContexts;
use App\MediaManager\MediaManagerUpdateOptionsResolver;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\FakeConnectionModule;

/** The media manager half of Ask Connections to Rescan, and the rename, unmonitor and removal beside it. */
final class MediaManagerUpdateOptionsResolverTest extends TestCase
{
    private MediaManagerPathContexts&Stub $pathContexts;
    private TitlePathResolver&Stub $titlePathResolver;
    private MediaManagerFileRenamers $fileRenamers;

    protected function setUp(): void
    {
        // getTitlePath is mocked because it normally walks the title-path chain;
        // here it just echoes the input so the resolver's de-dup + context logic
        // is what the tests exercise.
        $this->pathContexts = self::createStub(MediaManagerPathContexts::class);
        $this->titlePathResolver = self::createStub(TitlePathResolver::class);
        $this->titlePathResolver->method('getTitlePath')->willReturnCallback(fn(string $p): string => $p);
        $renamer = self::createStub(MediaManagerFileRenamer::class);
        $renamer->method('types')->willReturn(['sonarr', 'radarr']);
        $this->fileRenamers = new MediaManagerFileRenamers(['sonarr' => $renamer, 'radarr' => $renamer]);
    }

    private function resolver(): MediaManagerUpdateOptionsResolver
    {
        return new MediaManagerUpdateOptionsResolver($this->pathContexts, $this->titlePathResolver, $this->fileRenamers);
    }

    /** @param 'sonarr'|'radarr'|'lidarr' $type */
    private function context(string $type): MediaManagerPathContext
    {
        return new MediaManagerPathContext($type, '', notifiesOnChanges: true);
    }

    /** Paired actions retain the connection opt-out and trim its displayed name. */
    public function testPairedAnswersRespectTheFileChangeOptOut(): void
    {
        $this->pathContexts->method('contextFor')->willReturn($this->optedOut('sonarr', '  Main  '));
        foreach ([
            $this->resolver()->resolveUpdateAndUnmonitor(['/library/title']),
            $this->resolver()->resolveUpdateAndRename(['/library/title']),
        ] as $answers) {
            foreach ($answers as $answer) {
                self::assertFalse($answer['enabled']);
                self::assertStringStartsWith('Sonarr (Main) has', $answer['reason']);
            }
        }
    }

    /** Title roots and unresolved file paths each reach their owning connection. */
    public function testResolvedTitlePathsAndUnresolvedFilePathsReachTheirOwners(): void
    {
        $paths = self::createStub(TitlePathResolver::class);
        $paths->method('getTitlePath')->willReturnCallback(static fn(string $path): string => $path === '/library/title/file.mkv' ? '/library/title' : '');
        $processor = $this->createMock(MediaManagerPathContexts::class);
        $sonarr = $this->context('sonarr');
        $processor->expects($this->exactly(2))->method('contextFor')->willReturnCallback(
            static fn(string $path): ?MediaManagerPathContext => in_array($path, ['/library/title', '/unresolved/file.mkv'], true) ? $sonarr : null,
        );
        $answer = (new MediaManagerUpdateOptionsResolver($processor, $paths, $this->fileRenamers))
            ->resolve(['/library/title/file.mkv', '/unresolved/file.mkv']);
        self::assertSame(['enabled' => true, 'label' => 'Ask Connections to Rescan', 'reason' => '', 'names' => ['Sonarr']], $answer);
    }

    /** An unsupported owner keeps the reason that identifies the unsupported product. */
    public function testUnsupportedOwnerRetainsItsSpecificUnavailableReason(): void
    {
        $context = new MediaManagerPathContext('readarr', '', notifiesOnChanges: true);
        $this->pathContexts->method('contextFor')->willReturn($context);
        self::assertSame([
            'enabled' => false, 'label' => 'Ask Connections to Rescan',
            'reason' => 'The connection that owns this path is Readarr, which this option cannot drive.', 'names' => [],
        ], $this->resolver()->resolve(['/library/book']));
    }

    public function testEmptyPathListIsDisabled(): void
    {
        $data = $this->resolver()->resolve([]);
        self::assertFalse($data['enabled']);
        self::assertSame([], $data['names']);
    }

    /**
     * Every unavailable answer names its own cause, because the dialog has nowhere else to
     * get one: a grayed-out checkbox with only its own label on it is a dead end, and the
     * two causes here send the reader somewhere different. One to add a root folder, one
     * to accept that this product cannot be driven from a file operation at all.
     */
    public function testAnUnownedPathAndAnUnsupportedProductGiveDifferentReasons(): void
    {
        $unowned = self::createStub(MediaManagerPathContexts::class);
        $unowned->method('contextFor')->willReturn(null);
        $unownedData = (new MediaManagerUpdateOptionsResolver($unowned, $this->titlePathResolver, $this->fileRenamers))
            ->resolve(['/media/manual/clip.mkv']);

        $other = new MediaManagerPathContext('readarr', '', notifiesOnChanges: true);
        $this->pathContexts->method('contextFor')->willReturn($other);
        $unsupportedData = $this->resolver()->resolve(['/media/books/one']);

        self::assertFalse($unownedData['enabled']);
        self::assertFalse($unsupportedData['enabled']);
        self::assertStringContainsString('root folder covering this selection', $unownedData['reason']);
        self::assertStringContainsString('Readarr', $unsupportedData['reason']);
    }

    /** An available answer carries no sentence. `reason` is empty exactly when enabled. */
    public function testAnAvailableAnswerCarriesNoReason(): void
    {
        $this->pathContexts->method('contextFor')->willReturn($this->context('sonarr'));
        $data = $this->resolver()->resolve(['/media/a']);

        self::assertTrue($data['enabled']);
        self::assertSame('', $data['reason']);
    }

    /** The trash preview's two answers name the same products and share one reason. */
    public function testTheUpdateAndUnmonitorAnswersDifferOnlyInWording(): void
    {
        $this->pathContexts->method('contextFor')
            ->willReturnOnConsecutiveCalls($this->context('sonarr'), $this->context('radarr'));
        $answers = $this->resolver()->resolveUpdateAndUnmonitor(['/media/sonarr-title', '/media/radarr-title']);

        self::assertSame(['enabled' => true, 'label' => 'Ask Connections to Rescan', 'reason' => '', 'names' => ['Sonarr', 'Radarr']], $answers['update']);
        self::assertSame(['enabled' => true, 'label' => 'Unmonitor in Media Manager', 'reason' => '', 'names' => ['Sonarr', 'Radarr']], $answers['unmonitor']);

        $none = (new MediaManagerUpdateOptionsResolver(self::createStub(MediaManagerPathContexts::class), $this->titlePathResolver, $this->fileRenamers))
            ->resolveUpdateAndUnmonitor(['/media/manual/clip.mkv']);
        self::assertSame('Unmonitor in Media Manager', $none['unmonitor']['label']);
        self::assertSame($none['update']['reason'], $none['unmonitor']['reason']);
        self::assertNotSame('', $none['unmonitor']['reason']);
    }

    public function testTheRenameAnswerNamesSonarrAndLeavesLidarrOut(): void
    {
        $this->pathContexts->method('contextFor')
            ->willReturnOnConsecutiveCalls($this->context('sonarr'), $this->context('lidarr'));
        $answers = $this->resolver()->resolveUpdateAndRename(['/media/sonarr-title', '/media/lidarr-album']);

        self::assertSame(['enabled' => true, 'label' => 'Ask Connections to Rescan', 'reason' => '', 'names' => ['Sonarr', 'Lidarr']], $answers['update']);
        self::assertSame(['enabled' => true, 'label' => 'Rename in Sonarr', 'reason' => '', 'names' => ['Sonarr', 'Lidarr']], $answers['rename']);
    }

    public function testASelectionLidarrAloneOwnsCannotBeRenamed(): void
    {
        $this->pathContexts->method('contextFor')->willReturn($this->context('lidarr'));
        $answers = $this->resolver()->resolveUpdateAndRename(['/media/lidarr-album']);

        self::assertTrue($answers['update']['enabled']);
        self::assertSame(
            ['enabled' => false, 'label' => 'Rename in Media Managers', 'reason' => 'Tabularr renames files through Sonarr and Radarr, not Lidarr.', 'names' => []],
            $answers['rename'],
        );
    }

    /** A media manager's rename availability follows the service registered for its type. */
    public function testAFakeTypeOffersRenameOnlyWithARegisteredRenamer(): void
    {
        FakeConnectionModule::$descriptors = [
            new ConnectionTypeDescriptor('fakemanager', ConnectionRole::MediaManager, 'Fake Manager', 1234, null, ScanRequests::All, MediaKind::Series),
        ];
        try {
            ConnectionTypes::install([FakeConnectionModule::class]);
            $this->pathContexts->method('contextFor')->willReturn(
                new MediaManagerPathContext('fakemanager', 'Fake', notifiesOnChanges: true),
            );
            $renamer = self::createStub(MediaManagerFileRenamer::class);
            $renamer->method('types')->willReturn(['fakemanager']);
            $withRenamer = new MediaManagerUpdateOptionsResolver(
                $this->pathContexts,
                $this->titlePathResolver,
                new MediaManagerFileRenamers(['fakemanager' => $renamer]),
            );
            $withoutRenamer = new MediaManagerUpdateOptionsResolver(
                $this->pathContexts,
                $this->titlePathResolver,
                new MediaManagerFileRenamers([]),
            );

            self::assertSame([
                'update' => ['enabled' => true, 'label' => 'Ask Connections to Rescan', 'reason' => '', 'names' => ['Fake']],
                'rename' => ['enabled' => true, 'label' => 'Rename in Fake Manager', 'reason' => '', 'names' => ['Fake']],
            ], $withRenamer->resolveUpdateAndRename(['/fake/title']));
            self::assertSame([
                'update' => ['enabled' => true, 'label' => 'Ask Connections to Rescan', 'reason' => '', 'names' => ['Fake']],
                'rename' => ['enabled' => false, 'label' => 'Rename in Media Managers', 'reason' => 'Tabularr renames files through Sonarr and Radarr, not Fake Manager.', 'names' => []],
            ], $withoutRenamer->resolveUpdateAndRename(['/fake/title']));
        } finally {
            ConnectionTypes::install(ConnectionsDefinitions::MODULES);
            FakeConnectionModule::$descriptors = [];
        }
    }

    public function testSonarrOnlyPathsNameSonarr(): void
    {
        $this->pathContexts->method('contextFor')->willReturn($this->context('sonarr'));
        $data = $this->resolver()->resolve(['/media/a', '/media/b']);
        self::assertTrue($data['enabled']);
        self::assertSame(['Sonarr'], $data['names']);
    }

    public function testMixedSonarrAndRadarrPathsNameBoth(): void
    {
        $this->pathContexts->method('contextFor')
            ->willReturnOnConsecutiveCalls($this->context('sonarr'), $this->context('radarr'));
        $data = $this->resolver()->resolve(['/media/sonarr-title', '/media/radarr-title']);
        self::assertTrue($data['enabled']);
        self::assertSame(['Sonarr', 'Radarr'], $data['names']);
    }

    public function testAnUnmappedPathDisablesTheToggle(): void
    {
        // Any path whose context is null (no Servarr match) disables the toggle
        // for the whole selection, matching the move/copy behavior.
        $this->pathContexts->method('contextFor')->willReturn(null);
        $data = $this->resolver()->resolve(['/media/unknown']);
        self::assertFalse($data['enabled']);
    }

    public function testALidarrPathNamesLidarr(): void
    {
        $this->pathContexts->method('contextFor')->willReturn($this->context('lidarr'));
        $data = $this->resolver()->resolve(['/media/music']);
        self::assertTrue($data['enabled']);
        self::assertSame(['Lidarr'], $data['names']);
    }

    public function testMixedSonarrRadarrAndLidarrNameAll(): void
    {
        $this->pathContexts->method('contextFor')->willReturnOnConsecutiveCalls(
            $this->context('sonarr'),
            $this->context('radarr'),
            $this->context('lidarr'),
        );

        $data = $this->resolver()->resolve(['/series/show', '/movies/movie', '/music/album']);

        self::assertTrue($data['enabled']);
        self::assertSame(['Sonarr', 'Radarr', 'Lidarr'], $data['names']);
    }

    public function testRemovalResolverOffersAlbumLevelLidarrRemoval(): void
    {
        $this->pathContexts->method('contextFor')->willReturn($this->context('lidarr'));

        $data = $this->resolver()->resolveRemoval(['/media/music/Artist/Album']);

        self::assertTrue($data['enabled']);
        self::assertSame('Remove from Lidarr', $data['label']);
    }

    /**
     * The sentence names the connection, because an install with two Sonarrs otherwise
     * leaves the reader guessing which one to go and check.
     */
    public function testAConnectionWithFileChangeUpdatesOffDisablesTheToggle(): void
    {
        $this->pathContexts->method('contextFor')->willReturn($this->optedOut('sonarr', 'Main'));

        $data = $this->resolver()->resolve(['/media/a']);

        self::assertFalse($data['enabled']);
        self::assertStringContainsString(NameMark::fromStars('Sonarr (Main) has *Scan Requests* set to *Off*'), $data['reason']);
        self::assertStringContainsString(SettingsPath::Connections->value, $data['reason']);
    }

    /** A connection saved without a name falls back to the product on its own. */
    public function testAnUnnamedConnectionIsNamedByItsProduct(): void
    {
        $this->pathContexts->method('contextFor')->willReturn($this->optedOut('radarr', ''));

        $data = $this->resolver()->resolve(['/media/a']);

        self::assertStringStartsWith(NameMark::fromStars('Radarr has *Scan Requests*'), $data['reason']);
    }

    /**
     * One opted-out path does not disable the box for a selection that also holds an
     * opted-in one. The adapter's rescan already skips per path, so the run has
     * work to do, and the answer names only the connection that will hear about it.
     */
    public function testAnOptedOutPathIsSkippedRatherThanDisablingTheWholeSelection(): void
    {
        $this->pathContexts->method('contextFor')->willReturnOnConsecutiveCalls(
            $this->optedOut('sonarr', 'Main'),
            $this->context('radarr'),
        );

        $data = $this->resolver()->resolve(['/series/show', '/movies/movie']);

        self::assertTrue($data['enabled']);
        self::assertSame(['Radarr'], $data['names']);
        self::assertSame('', $data['reason']);
    }

    /** @param 'sonarr'|'radarr'|'lidarr' $type */
    private function optedOut(string $type, string $name): MediaManagerPathContext
    {
        return new MediaManagerPathContext($type, $name, notifiesOnChanges: false);
    }

    public function testRemovalDoesNotRequireTheFileChangeOptIn(): void
    {
        $this->pathContexts->method('contextFor')->willReturn(
            new MediaManagerPathContext('sonarr', '', notifiesOnChanges: false),
        );

        $data = $this->resolver()->resolveRemoval(['/media/a']);

        self::assertTrue($data['enabled']);
        self::assertSame('Remove from Sonarr', $data['label']);
    }

    public function testEmptyStringsAreSkippedAndDoNotBlockResolution(): void
    {
        $this->pathContexts->method('contextFor')->willReturn($this->context('radarr'));
        $data = $this->resolver()->resolve(['', '/media/radarr-title']);
        self::assertTrue($data['enabled']);
        self::assertSame(['Radarr'], $data['names']);
    }

    public function testDuplicateOnDiskPathsResolveOnce(): void
    {
        // Two paths that normalize to the same on-disk key make only one context
        // lookup, so a single radarr result enables the toggle for "both".
        $this->pathContexts->method('contextFor')->willReturn($this->context('radarr'));
        $data = $this->resolver()->resolve(['/media/title', '/media/title/']);
        self::assertTrue($data['enabled']);
        self::assertSame(['Radarr'], $data['names']);
    }
}
