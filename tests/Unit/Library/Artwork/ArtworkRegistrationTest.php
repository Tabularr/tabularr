<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Artwork;

use App\Config\Model\MediaKind;
use App\Config\Registry\LibraryRegistry;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Identity\MediaItemIdentityResolver;
use App\Library\Paths\MediaTypeClassifier;
use App\Library\Scanner\EdgeHashReader;
use App\Library\Scanner\FilmFileRoleParser;
use App\Library\Scanner\MediaKindEntryParsers;
use App\Library\Scanner\TitleMetadataParser;
use App\Library\Services\LiveFileRegistrar;
use App\Library\ValueObjects\EntryNumbers;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Artwork\ArtworkTest;
use Tests\Support\Library\BuildsTitleMakingFileRules;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Pins AddIndependent's registrar path to companion identity for exported artwork. */
final class ArtworkRegistrationTest extends LibraryMutationDatabaseTest
{
    use BuildsTitleMakingFileRules;

    use CreatesTemporaryDirectories;

    /** @return iterable<string, array{MediaKind, string}> */
    public static function images(): iterable
    {
        yield 'movie poster' => [MediaKind::Movie, 'poster.jpg'];
        yield 'series poster' => [MediaKind::Series, 'poster.png'];
        yield 'season poster' => [MediaKind::Series, 'Season02.jpg'];
    }

    #[DataProvider('images')]
    public function testAnImageRegistersAsACompanionWithoutCreatingAnEntry(MediaKind $kind, string $name): void
    {
        $title = $this->createTemporaryDirectory('artwork-registration');
        $path = $title . '/' . $name;
        file_put_contents($path, base64_decode(ArtworkTest::PNG));
        $registrar = $this->registrar($kind);
        $registered = $registrar->register($path, $title);
        self::assertNotNull($registered);
        self::assertSame([['kind' => 'companion']], $this->rows('SELECT kind FROM media_items'));
        self::assertSame([['kind' => $kind->titleKind()]], $this->rows('SELECT kind FROM media_titles'));
        self::assertSame([], $this->rows('SELECT * FROM media_entries'));
        self::assertSame([], $this->rows('SELECT * FROM media_volumes'));
        self::assertCount(1, $this->rows('SELECT id FROM media_files'));
        self::assertNotNull($registrar->register($path, $title));
        self::assertCount(1, $this->rows('SELECT id FROM media_files'));
    }

    /** A cover in an album folder no track made a title of registers once, without a title. */
    public function testAnAlbumCoverWithNoAlbumRegistersWithoutATitle(): void
    {
        $album = $this->createTemporaryDirectory('artwork-registration');
        $path = $album . '/cover.jpg';
        file_put_contents($path, base64_decode(ArtworkTest::PNG));
        $registrar = $this->registrar(MediaKind::Music);

        $registered = $registrar->register($path, $album);
        self::assertNotNull($registered);
        self::assertNull($registered['media_item_id']);
        self::assertNotNull($registrar->register($path, $album));

        self::assertSame([], $this->rows('SELECT id FROM media_titles'));
        self::assertSame([], $this->rows('SELECT id FROM media_items'));
        self::assertSame([['media_item_id' => null]], $this->rows('SELECT media_item_id FROM media_files WHERE deleted_at IS NULL'));
    }

    private function registrar(MediaKind $kind): LiveFileRegistrar
    {
        $libraries = self::createStub(LibraryRegistry::class);
        $libraries->method('getMediaKindForPath')->willReturn($kind);
        $classifier = new MediaTypeClassifier($libraries);
        $parsers = self::createStub(MediaKindEntryParsers::class);
        $parsers->method('parse')->willReturn(EntryNumbers::none());
        $identity = new MediaItemIdentityResolver(new MediaIdentityRepository($this->main, $this->logger, $this->factory), $classifier, $parsers, new FilmFileRoleParser(), new \App\Library\Identity\FilmPartStacks(new MediaIdentityRepository($this->main, $this->logger, $this->factory), new FilmFileRoleParser(), new \App\Library\Scanner\MediaPartParser(), new \App\Library\Identity\PartsReadAgain(new MediaIdentityRepository($this->main, $this->logger, $this->factory), new \App\Library\Scanner\MediaPartParser(), $this->logger), $this->logger), new \App\Library\Identity\EntryPartStacks(new MediaIdentityRepository($this->main, $this->logger, $this->factory), new \App\Library\Scanner\MediaPartParser(), new \App\Library\Identity\PartsReadAgain(new MediaIdentityRepository($this->main, $this->logger, $this->factory), new \App\Library\Scanner\MediaPartParser(), $this->logger), $this->logger), $this->logger);
        $files = new MediaFileRepository($this->main, $this->logger, $this->factory);
        return new LiveFileRegistrar(
            $files,
            new MediaFileLifecycleRepository($this->main, $this->logger, $this->factory, $this->transaction, $files),
            $identity,
            new TitleMetadataParser($this->logger, $libraries),
            self::createStub(EdgeHashReader::class),
            $this->transaction,
            $this->logger,
            new ResultHandler($this->logger),
            self::titleMakingFileRule(),
            self::idleUntitledFileAdopter(),
        );
    }
}
