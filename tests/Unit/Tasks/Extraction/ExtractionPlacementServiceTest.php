<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Extraction;

use App\Core\Files\WritePolicy;
use App\Core\Files\WriteRefusal;
use App\Core\Files\WriteVerdict;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Access\LibraryPathGuard;
use App\Library\Libraries\LibraryRepository;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Extraction\ExtractionPlacementService;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesDirectoryLinks;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Tests destination refusals and output identity across library and work folder boundaries. */
final class ExtractionPlacementServiceTest extends TestCase
{
    use CreatesDirectoryLinks;
    use CreatesTemporaryDirectories;

    /**
     * @param list<string> $libraries
     * @param list<string> $work
     */
    private function service(array $libraries = [], array $work = [], bool $writable = true): ExtractionPlacementService
    {
        $repository = self::createStub(LibraryRepository::class);
        $repository->method('listPathStrings')->willReturnCallback(
            static fn(?array $libraryIds = null, bool $includeWorkFolders = false): Result => Result::successWithArray($includeWorkFolders ? [...$libraries, ...$work] : $libraries),
        );
        $handler = self::createStub(ResultHandler::class);
        $guard = new LibraryPathGuard($repository, self::createStub(LoggerInterface::class), $handler);
        $policy = self::createStub(WritePolicy::class);
        $policy->method('verdictFor')->willReturn($writable ? WriteVerdict::allowed() : WriteVerdict::refused(WriteRefusal::GlobalReadOnly, 'Read only.'));
        return new ExtractionPlacementService($guard, $policy, $handler);
    }

    public function testBesideOutputsFollowVisibilityAndScanRules(): void
    {
        foreach ([false, true] as $hidden) {
            foreach ([false, true] as $skipHidden) {
                $result = $this->service()->prepare('', false, $hidden, $skipHidden);
                self::assertTrue($result->isSuccess());
                self::assertSame($hidden, $result->getValue()->hidden);
                self::assertSame($hidden && $skipHidden ? OutputKind::AddUntracked : OutputKind::Add, $result->getValue()->kind);
                self::assertSame('/source', $result->getValue()->folderFor('/source/Movie.mkv'));
            }
        }
    }

    public function testVideoBesideSourceRequiresHiddenScanExclusion(): void
    {
        self::assertTrue($this->service()->prepare('', true, false, false)->isFailure());
        $result = $this->service()->prepare('', true, false, true);
        self::assertTrue($result->isSuccess());
        self::assertTrue($result->getValue()->hidden);
        self::assertSame(OutputKind::AddUntracked, $result->getValue()->kind);
    }

    public function testDestinationInLibraryIsRefusedWithSeparatorAndCaseVariants(): void
    {
        $library = $this->createTemporaryDirectory('extract-library');
        $service = $this->service([$library]);
        self::assertTrue($service->prepare($library, false, true, true)->isFailure());
        if (PHP_OS_FAMILY === 'Windows') {
            self::assertTrue($service->prepare(strtoupper(str_replace('/', '\\', $library)), false, true, true)->isFailure());
        }
        mkdir($library . '/nested');
        self::assertTrue($service->prepare($library . '/nested/../nested', true, true, true)->isFailure());
    }

    public function testWorkFolderIsTrackedAndVideoIsVisible(): void
    {
        $folder = $this->createTemporaryDirectory('extract-work');
        $result = $this->service([], [$folder])->prepare($folder, true, true, true);
        self::assertTrue($result->isSuccess());
        self::assertFalse($result->getValue()->hidden);
        self::assertSame(OutputKind::AddIndependent, $result->getValue()->kind);
    }

    /**
     * A work folder configured as a link that `realpath()` leaves as written, as Windows does a
     * junction spelled through a volume name, keeps its spelling, so its outputs stay tracked.
     */
    public function testAWorkFolderConfiguredThroughALinkKeepsItsSpelling(): void
    {
        $base = $this->createTemporaryDirectory('extract-work-link');
        mkdir($base . '/real');
        $link = $base . '/work';
        $this->createVolumeNameJunction($base . '/real', $link);

        $result = $this->service([], [$link])->prepare($link, true, true, true);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(OutputKind::AddIndependent, $result->getValue()->kind);
        self::assertSame(PathNormalizer::normalize($link), $result->getValue()->folderFor($base . '/Movie.mkv'));
    }

    public function testOutsideDestinationIsUntrackedAndAudioHiddenOptionApplies(): void
    {
        $folder = $this->createTemporaryDirectory('extract-outside');
        foreach ([false, true] as $hidden) {
            $result = $this->service()->prepare($folder, false, $hidden, false);
            self::assertTrue($result->isSuccess());
            self::assertSame($hidden, $result->getValue()->hidden);
            self::assertSame(OutputKind::AddUntracked, $result->getValue()->kind);
        }
    }

    public function testMissingFileAndRefusedDestinationsNameThePath(): void
    {
        $folder = $this->createTemporaryDirectory('extract-refused');
        file_put_contents($folder . '/file', 'x');
        foreach ([$folder . '/missing', $folder . '/file'] as $path) {
            $result = $this->service()->prepare($path, false, true, true);
            self::assertTrue($result->isFailure());
            self::assertStringContainsString($path, $result->getMessage());
        }
        $result = $this->service(writable: false)->prepare($folder, false, true, true);
        self::assertTrue($result->isFailure());
        self::assertStringContainsString(basename($folder), $result->getMessage());
        self::assertTrue($this->service(writable: false)->checkWritable($folder)->isFailure());
    }
}
