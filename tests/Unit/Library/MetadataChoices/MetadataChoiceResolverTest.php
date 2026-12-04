<?php

declare(strict_types=1);

namespace Tests\Unit\Library\MetadataChoices;

use App\Config\Config;
use App\Config\Model\LibraryPath;
use App\Config\Model\MetadataSource;
use App\Core\Models\Result;
use App\Library\MetadataChoices\LibraryPathChoices;
use App\Library\MetadataChoices\MetadataChoiceResolver;
use App\Library\MetadataChoices\MetadataChoices;
use App\Library\MetadataChoices\TitleMetadataChoiceRepository;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\LibraryMutationDatabaseTest;

/** A title's metadata choices, as they are stored and as they resolve over the install's. */
final class MetadataChoiceResolverTest extends LibraryMutationDatabaseTest
{
    private const string NOW = '2026-11-24 12:00:00';

    /** @var list<LibraryPath> */
    private array $paths = [];

    private bool $useOriginalTitle = false;

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([1, 2, 3] as $id) {
            $this->exec("INSERT INTO media_titles (id, title_path, title, kind, created_at, updated_at) VALUES ($id, '/lib/$id', 'T', 'series', '" . self::NOW . "', '" . self::NOW . "')");
        }
    }

    public function testWhatIsSavedIsReadAndAnEmptyChoiceLeavesNoRow(): void
    {
        $choices = new MetadataChoices(MetadataSource::from('themoviedb'), 'es-MX', 'MX', false);
        self::assertTrue($this->repository()->save([1 => $choices, 2 => new MetadataChoices(providerLanguage: 'ja-JP')])->isSuccess());

        self::assertEquals([1 => $choices], $this->repository()->forTitles([1, 3])->getValue());
        self::assertEquals([1 => $choices, 2 => new MetadataChoices(providerLanguage: 'ja-JP')], $this->repository()->all()->getValue());

        self::assertTrue($this->repository()->save([1 => new MetadataChoices()])->isSuccess());
        self::assertSame([2], array_keys($this->repository()->all()->getValue()));
        self::assertSame([['use_original_title' => null]], $this->rows('SELECT use_original_title FROM media_title_metadata_choices'));
    }

    /** One title that cannot be written leaves every title of the save as it was. */
    public function testASaveIsAllOrNothing(): void
    {
        $this->exec('PRAGMA foreign_keys = ON');

        self::assertTrue($this->repository()->save([1 => new MetadataChoices(providerLanguage: 'ja-JP'), 99 => new MetadataChoices(providerLanguage: 'ja-JP')])->isFailure());
        self::assertSame([], $this->repository()->all()->getValue());
    }

    public function testEachPartTakesTheTitlesChoiceElseTheInstalls(): void
    {
        self::assertTrue($this->repository()->save([1 => new MetadataChoices(providerLanguage: 'es-MX'), 2 => new MetadataChoices(MetadataSource::from('plex'), certificationCountry: 'GB')])->isSuccess());

        $set = $this->resolver()->forTitles([1, 2, 3])->getValue();

        self::assertSame([null, 'es-MX', true, 'US', false, false], array_values(get_object_vars($set->for(1))));
        self::assertSame([MetadataSource::from('plex'), 'en-US', false, 'GB', true, false], array_values(get_object_vars($set->for(2))));
        self::assertSame([null, 'en-US', false, 'US', false, false], array_values(get_object_vars($set->for(3))));
        self::assertSame([1, 2], array_keys($this->resolver()->forEveryTitle()->getValue()->byTitle));
    }

    /** A source whose type the catalog no longer knows is not chosen. */
    public function testAnUnknownFirstSourceReadsAsNone(): void
    {
        $this->exec("INSERT INTO media_title_metadata_choices (media_title_id, first_source, provider_language, chosen_at) VALUES (1, 'gone', 'fr-FR', '" . self::NOW . "')");

        self::assertEquals([1 => new MetadataChoices(providerLanguage: 'fr-FR')], $this->repository()->all()->getValue());
    }

    private function repository(): TitleMetadataChoiceRepository
    {
        return new TitleMetadataChoiceRepository($this->main, $this->logger, $this->factory);
    }

    /** The nearest level wins, each part by itself, and a title outside the path is not touched. */
    public function testAPartATitleDidNotChooseTakesItsLibraryPaths(): void
    {
        $this->paths = [new LibraryPath('/lib/1', 'series', 1, null, false, metadataSource: 'plex', providerLanguage: 'ja-JP'), new LibraryPath('/lib/2', 'series', 1, null, false)];
        $this->exec("INSERT INTO media_titles (id, title_path, title, kind, created_at, updated_at) VALUES (4, '/lib/1/Show', 'T', 'series', '" . self::NOW . "', '" . self::NOW . "')");
        self::assertTrue($this->repository()->save([4 => new MetadataChoices(providerLanguage: 'es-MX', certificationCountry: 'MX')])->isSuccess());
        $plex = MetadataSource::from('plex');

        foreach ([$this->resolver()->forTitles([1, 2, 3, 4])->getValue(), $this->resolver()->forEveryTitle()->getValue()] as $set) {
            self::assertSame([$plex, 'ja-JP', true, 'US', false, false], array_values(get_object_vars($set->for(1))));
            self::assertSame([null, 'en-US', false, 'US', false, false], array_values(get_object_vars($set->for(2))));
            self::assertSame([$plex, 'es-MX', true, 'MX', true, false], array_values(get_object_vars($set->for(4))));
            self::assertEqualsCanonicalizing([1, 4], array_keys($set->byTitle));
        }
        $set = $this->resolver()->withParts([1, 4])->getValue();
        self::assertSame([[], ['language', 'certification_country']], [$set->partsOf(1), $set->partsOf(4)], 'What a path chose is no choice of the title.');
        self::assertSame([$plex, 'fr-FR'], [($of = $this->resolver()->of([9 => new MetadataChoices(providerLanguage: 'fr-FR')], [9 => '/lib/1/New']))->for(9)->firstSource, $of->for(9)->providerLanguage]);
    }

    /** A path holds only what counts for its media type, and a path of no type holds titles of any. */
    public function testAPathsChoicesFollowItsMediaType(): void
    {
        $path = static fn(string $type, string $source): LibraryPath => new LibraryPath('/lib', $type, 1, null, false, metadataSource: $source, providerLanguage: 'ja-JP', certificationCountry: 'JP');

        self::assertEquals(new MetadataChoices(MetadataSource::from('plex')), LibraryPathChoices::of($path('music', 'plex')));
        self::assertTrue(LibraryPathChoices::of($path('music', 'themoviedb'))->isEmpty());
        self::assertEquals(new MetadataChoices(null, 'ja-JP', 'JP'), LibraryPathChoices::of($path('movie', 'mediainfo')));
        self::assertEquals(new MetadataChoices(MetadataSource::from('themoviedb'), 'ja-JP', 'JP'), LibraryPathChoices::of($path('unknown', 'themoviedb')));
        self::assertTrue(LibraryPathChoices::of(new LibraryPath('/lib', 'series', 1, null, false, episodeOrder: 'dvd'))->isEmpty(), 'The order chain reads the order.');
    }

    /** Use Original Title takes the title's answer, else its path's, else the install's, and a No wins over a Yes. */
    public function testUseOriginalTitleHasThreeLevels(): void
    {
        $this->useOriginalTitle = true;
        $this->paths = [new LibraryPath('/lib/1', 'series', 1, null, false, useOriginalTitle: false), new LibraryPath('/lib/2', 'music', 1, null, false, useOriginalTitle: false)];
        $this->exec("INSERT INTO media_titles (id, title_path, title, kind, created_at, updated_at) VALUES (4, '/lib/1/Show', 'T', 'series', '" . self::NOW . "', '" . self::NOW . "')");
        self::assertTrue($this->repository()->save([4 => new MetadataChoices(useOriginalTitle: true)])->isSuccess());

        $set = $this->resolver()->forTitles([1, 2, 3, 4])->getValue();

        self::assertSame(
            [false, true, true, true],
            array_map(static fn(int $id): bool => $set->for($id)->useOriginalTitle, [1, 2, 3, 4]),
            'A path of music has no such choice.',
        );
        self::assertSame(['original_title'], $this->resolver()->withParts([4])->getValue()->partsOf(4));
    }

    /** With no path's choice, no title path is read. */
    public function testNoTitlePathIsReadWhereNoPathChoseAnything(): void
    {
        $this->paths = [new LibraryPath('/lib', 'series', 1, null, false)];
        $repository = $this->createMock(TitleMetadataChoiceRepository::class);
        $repository->method('forTitles')->willReturn(Result::successWithArray([]));
        $repository->method('all')->willReturn(Result::successWithArray([]));
        $repository->expects(self::never())->method('paths');
        $repository->expects(self::never())->method('pathsUnder');

        self::assertSame([], $this->resolver($repository)->forTitles([1])->getValue()->byTitle);
        self::assertSame([], $this->resolver($repository)->forEveryTitle()->getValue()->byTitle);
    }

    private function resolver(?TitleMetadataChoiceRepository $repository = null): MetadataChoiceResolver
    {
        $config = self::createStub(Config::class);
        $config->method('settingString')->willReturnMap([['metadata.provider_language', 'en-US'], ['metadata.certification_country', 'US']]);

        $config->method('settingBool')->willReturn($this->useOriginalTitle);

        return new MetadataChoiceResolver($repository ?? $this->repository(), $config, new LibraryPathChoices(FixedLibraryRegistry::withPaths($this->paths)));
    }
}
