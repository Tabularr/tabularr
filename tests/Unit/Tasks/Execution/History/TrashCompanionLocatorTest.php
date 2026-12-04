<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution\History;

use App\Config\Config;
use App\Core\Models\Result;
use App\Library\Files\TrashCopy;
use App\Library\Files\TrashCopyRepository;
use App\Tasks\Execution\History\TrashCompanionLocator;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TrashLocationsFactory;

final class TrashCompanionLocatorTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** A recorded copy inside a `.trash` resolves, and one outside every root or with no row does not. */
    public function testOnlyARecordedCopyInsideATrashRootResolves(): void
    {
        $library = $this->createTemporaryDirectory('companion-locator');
        mkdir($library . '/.trash/task', 0777, true);
        $copy = $library . '/.trash/task/a.en.CLEANED.srt.trashed';
        file_put_contents($copy, 'subtitle');
        $foreign = $library . '/a.mkv';
        file_put_contents($foreign, 'live media');

        $locator = $this->locator([1 => $copy, 2 => $foreign]);

        self::assertSame(str_replace('\\', '/', (string) realpath($copy)), $locator->path(1)->getValue());
        self::assertSame('', $locator->path(2)->getValue(), 'a live library file is not a trash copy');
        self::assertSame('', $locator->path(3)->getValue(), 'an id with no row');
    }

    /** A copy on a share that gives no answer is a file system failure, at once. */
    public function testACopyOnASilentShareIsNotAnswering(): void
    {
        $copies = self::createStub(TrashCopyRepository::class);
        $copies->method('find')->willReturn(Result::successWithNullableObject(
            new TrashCopy(1, 5, '//nas/media/a.mkv', null, 9, 'task', 'cleaned_subtitle', '//nas/media/.trash/task/a.srt.trashed', null, null, null, null, '2026-11-05 00:00:00'),
            TrashCopy::class,
            '',
        ));
        $disk = new \Tests\Support\Files\InProcessDiskQuestions();
        $locator = new TrashCompanionLocator($copies, TrashLocationsFactory::forConfig(self::createStub(Config::class)), \Tests\Support\Files\ProbeGuardFactory::silentShare('//nas/media', $disk));

        $located = $locator->path(1);

        self::assertTrue($located->isFileSystemFailure());
        self::assertSame(['//nas/media'], $disk->asked);
    }

    /** An id that cannot exist never reaches the database. */
    public function testAnImpossibleIdAsksNothing(): void
    {
        $copies = $this->createMock(TrashCopyRepository::class);
        $copies->expects(self::never())->method('find');
        $locator = new TrashCompanionLocator($copies, TrashLocationsFactory::forConfig(self::createStub(Config::class)), \Tests\Support\Files\ProbeGuardFactory::probesEverything());

        self::assertSame('', $locator->path(0)->getValue());
        self::assertSame('', $locator->path(-1)->getValue());
    }

    public function testADatabaseFailureIsReturned(): void
    {
        $copies = self::createStub(TrashCopyRepository::class);
        $copies->method('find')->willReturn(Result::databaseFailure('locked'));
        $locator = new TrashCompanionLocator($copies, TrashLocationsFactory::forConfig(self::createStub(Config::class)), \Tests\Support\Files\ProbeGuardFactory::probesEverything());

        self::assertTrue($locator->path(8)->isFailure());
    }

    /** @param array<int, string> $paths */
    private function locator(array $paths): TrashCompanionLocator
    {
        $copies = self::createStub(TrashCopyRepository::class);
        $copies->method('find')->willReturnCallback(
            static fn(int $id): Result => Result::successWithNullableObject(
                isset($paths[$id]) ? new TrashCopy($id, 5, '/tv/a.mkv', null, 9, 'task', 'cleaned_subtitle', $paths[$id], null, null, null, null, '2026-11-05 00:00:00') : null,
                TrashCopy::class,
                '',
            ),
        );

        return new TrashCompanionLocator($copies, TrashLocationsFactory::forConfig(self::createStub(Config::class)), \Tests\Support\Files\ProbeGuardFactory::probesEverything());
    }
}
