<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Models;

use App\Core\Database\BuiltQuery;
use App\Tasks\Batch\Contracts\ProcessorInterface;
use App\Tasks\Batch\Models\SearchMode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\RunOptionsFactory;

final class SearchModeTest extends TestCase
{
    public function testConstantsHaveCorrectValues(): void
    {
        // Pins the literal wire values. Search-mode strings are persisted and matched,
        // so a renamed constant is a silent data break that assertContains cannot catch.
        $this->assertSame('filesystem', SearchMode::FILESYSTEM);
        $this->assertSame('database', SearchMode::DATABASE);
        $this->assertSame('query', SearchMode::QUERY);
    }

    public function testValuesReturnsAllValidModes(): void
    {
        $values = SearchMode::values();

        $this->assertContains(SearchMode::FILESYSTEM, $values);
        $this->assertContains(SearchMode::DATABASE, $values);
        $this->assertContains(SearchMode::QUERY, $values);
        $this->assertCount(3, $values);
    }

    public function testNormalizeReturnsNullForNullInput(): void
    {
        $this->assertNull(SearchMode::normalize(null));
    }

    public function testNormalizeReturnsNullForEmptyString(): void
    {
        $this->assertNull(SearchMode::normalize(''));
    }

    public function testNormalizeReturnsLowercasedForValidModes(): void
    {
        $this->assertSame('filesystem', SearchMode::normalize('FILESYSTEM'));
        $this->assertSame('filesystem', SearchMode::normalize(' Filesystem '));
        $this->assertSame('database', SearchMode::normalize('Database'));
        $this->assertSame('query', SearchMode::normalize('QUERY'));
    }

    public function testNormalizeReturnsNullForInvalidModes(): void
    {
        $this->assertNull(SearchMode::normalize('invalid'));
        $this->assertNull(SearchMode::normalize('csv'));
        $this->assertNull(SearchMode::normalize('0'));
    }

    /** @return iterable<string, array{string, bool, ?string, string}> */
    public static function resolutions(): iterable
    {
        yield 'Automatic follows a query task for a person' => ['automatic', true, SearchMode::QUERY, SearchMode::QUERY];
        yield 'Automatic follows a database task for a person' => ['automatic', true, SearchMode::DATABASE, SearchMode::DATABASE];
        yield 'Automatic follows a filesystem task for a person' => ['automatic', true, SearchMode::FILESYSTEM, SearchMode::FILESYSTEM];
        yield 'Automatic with no task default walks' => ['automatic', true, null, SearchMode::FILESYSTEM];
        yield 'Automatic with an unknown task default walks' => ['automatic', true, 'invalid', SearchMode::FILESYSTEM];
        yield 'Automatic walks a query task for a trigger' => ['automatic', false, SearchMode::QUERY, SearchMode::FILESYSTEM];
        yield 'Automatic walks a database task for a trigger' => ['automatic', false, SearchMode::DATABASE, SearchMode::FILESYSTEM];
        yield 'a blank choice is Automatic' => ['', false, SearchMode::QUERY, SearchMode::FILESYSTEM];
        yield 'an unknown choice is Automatic' => ['bogus', true, SearchMode::QUERY, SearchMode::QUERY];
        yield 'Disk walks a query task for a person' => ['disk', true, SearchMode::QUERY, SearchMode::FILESYSTEM];
        yield 'Disk is case-insensitive' => [' Disk ', true, SearchMode::DATABASE, SearchMode::FILESYSTEM];
        yield 'Library Database runs a query task its query for a trigger' => ['database', false, SearchMode::QUERY, SearchMode::QUERY];
        yield 'Library Database lists a filesystem task for a trigger' => ['database', false, SearchMode::FILESYSTEM, SearchMode::DATABASE];
        yield 'Library Database lists a task with no default for a person' => ['database', true, null, SearchMode::DATABASE];
    }

    #[DataProvider('resolutions')]
    public function testResolveReadsTheFileSourceThenTheTaskDefault(string $fileSource, bool $startedByPerson, ?string $taskDefault, string $expected): void
    {
        $runOptions = RunOptionsFactory::with(['file_source' => $fileSource]);
        $runOptions->setStartedByPersonOrSchedule($startedByPerson);

        self::assertSame($expected, SearchMode::resolve($runOptions, $taskDefault));
    }

    /** @return iterable<string, array{array<string, mixed>, string, bool}> */
    public static function targets(): iterable
    {
        yield 'no targets' => [[], SearchMode::FILESYSTEM, false];
        yield 'named files walk in every mode' => [['files' => ['/library/a.mkv']], SearchMode::QUERY, true];
        yield 'named folders walk in filesystem mode' => [['directories' => ['/library/Show']], SearchMode::FILESYSTEM, true];
        yield 'run_all walks in filesystem mode' => [['run_all' => true], SearchMode::FILESYSTEM, true];
        yield 'named folders read the database in database mode' => [['directories' => ['/library/Show']], SearchMode::DATABASE, false];
        yield 'run_all reads the database in database mode' => [['run_all' => true], SearchMode::DATABASE, false];
        yield 'named folders read the database in query mode' => [['directories' => ['/library/Show']], SearchMode::QUERY, false];
    }

    /** @param array<string, mixed> $options */
    #[DataProvider('targets')]
    public function testWalksTargetsOnlyInFilesystemModeOrForNamedFiles(array $options, string $mode, bool $walks): void
    {
        self::assertSame($walks, SearchMode::walksTargets(RunOptionsFactory::with($options), $mode));
    }

    public function testFilesComeFromTheTaskQueryUnlessFilesAreNamed(): void
    {
        $processor = self::createStub(ProcessorInterface::class);
        $processor->method('getDefaultSearchMode')->willReturn(SearchMode::QUERY);
        $processor->method('getSearchQuery')->willReturn(new BuiltQuery('SELECT mf.file_path FROM media_files mf WHERE mf.deleted_at IS NULL'));

        self::assertTrue(SearchMode::filesComeFromQuery(RunOptionsFactory::with(['directories' => ['/library/Show']]), $processor));
        self::assertFalse(SearchMode::filesComeFromQuery(RunOptionsFactory::with(['files' => ['/library/a.mkv']]), $processor));
    }
}
