<?php

declare(strict_types=1);

namespace Tests\Support\MediaInfo;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Library\Exclusions\ScanExclusionPolicy;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\MediaInfoDerivation;
use App\MediaInfo\Models\MediaInfoRecord;
use Override;
use PHPUnit\Framework\Assert;

/**
 * Works out the MediaInfo values of every file a test stored as a database of an older version holds
 * them, its general row stamped below {@see MediaInfoDerivation::VERSION}, as MediaInfoDerivationDuty
 * does in the background, so a test that seeds rows by hand reads the values a read stores.
 */
final class WorksOutStoredMediaInfo
{
    public static function all(MainDatabase $main, LoggerInterface $logger): void
    {
        $exclusions = new class extends ScanExclusionPolicyFactory {
            public function __construct() {}

            #[Override]
            public function current(): ScanExclusionPolicy
            {
                return ScanExclusionPolicy::none();
            }
        };
        $repository = new MediaInfoRepository($main, $logger, new ResultHandler($logger), new SqliteRunnerFactory(), $exclusions);
        $ids = $repository->filesWaitingForDerivation(PHP_INT_MAX)->getValue();
        $files = [];
        foreach ($ids as $id) {
            $stored = $repository->findStoredRecordByMediaFileId($id)->getValue();
            Assert::assertInstanceOf(MediaInfoRecord::class, $stored);
            $files[] = ['stored' => $stored, 'derived' => MediaInfoDerivation::again($stored)];
        }
        $written = $repository->storeDerived($files);
        Assert::assertTrue($written->isSuccess(), $written->getMessage());
    }
}
