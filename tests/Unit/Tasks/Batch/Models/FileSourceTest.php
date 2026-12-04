<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Models;

use App\Tasks\Batch\Models\FileSource;
use App\Tasks\Execution\Models\MasterOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\RunOptionsFactory;

/** The File List Source choices, their names, and the source Automatic becomes for each launch. */
final class FileSourceTest extends TestCase
{
    public function testTheChoicesAreAutomaticDiskAndLibraryDatabaseInThatOrder(): void
    {
        self::assertSame(['automatic', 'disk', 'database'], FileSource::values());
        self::assertSame(['Automatic', 'Disk', 'Library Database'], array_column(FileSource::CHOICES, 'label'));
        self::assertSame('Library Database', FileSource::label(FileSource::DATABASE));
        self::assertSame('other', FileSource::label('other'));
    }

    public function testTheMasterOptionOffersTheChoicesAndStartsOnAutomatic(): void
    {
        $fields = array_column(MasterOptions::SCHEMA, null, 'key');

        self::assertSame(FileSource::CHOICES, $fields['file_source']['options']);
        self::assertSame('File List Source', $fields['file_source']['label']);
        self::assertTrue($fields['file_source']['folded']);
        self::assertSame(FileSource::AUTOMATIC, MasterOptions::resolveDefaults([], RunOptionsFactory::with())['file_source']);
    }

    /** @return iterable<string, array{?string, ?string}> */
    public static function spellings(): iterable
    {
        yield 'null is Automatic' => [null, FileSource::AUTOMATIC];
        yield 'blank is Automatic' => ['  ', FileSource::AUTOMATIC];
        yield 'case and space are ignored' => [' DISK ', FileSource::DISK];
        yield 'the database' => ['Database', FileSource::DATABASE];
        yield 'an old search mode is no choice' => ['filesystem', null];
        yield 'a label is no choice' => ['Library Database', null];
    }

    #[DataProvider('spellings')]
    public function testNormalizeAcceptsOnlyAChoice(?string $value, ?string $expected): void
    {
        self::assertSame($expected, FileSource::normalize($value));
    }

    /** @return iterable<string, array{string, bool, string}> */
    public static function launches(): iterable
    {
        yield 'Automatic for a person follows the task' => ['automatic', true, FileSource::AUTOMATIC];
        yield 'Automatic for a trigger walks' => ['automatic', false, FileSource::DISK];
        yield 'an unknown choice for a trigger walks as Automatic' => ['bogus', false, FileSource::DISK];
        yield 'Disk for a person walks' => ['disk', true, FileSource::DISK];
        yield 'Disk for a trigger walks' => ['disk', false, FileSource::DISK];
        yield 'Library Database for a person reads the library' => ['database', true, FileSource::DATABASE];
        yield 'Library Database for a trigger reads the library' => ['database', false, FileSource::DATABASE];
    }

    #[DataProvider('launches')]
    public function testEffectiveReadsTheChoiceThenWhoStartedTheRun(string $fileSource, bool $startedByPerson, string $expected): void
    {
        $runOptions = RunOptionsFactory::with(['file_source' => $fileSource]);
        $runOptions->setStartedByPersonOrSchedule($startedByPerson);

        self::assertSame($expected, FileSource::effective($runOptions));
    }

    public function testANewRunStartsAsAPersonsRun(): void
    {
        $runOptions = RunOptionsFactory::with();
        $runOptions->setStartedByPersonOrSchedule(false);
        $runOptions->beginRun();

        self::assertTrue($runOptions->isStartedByPersonOrSchedule());
    }
}
