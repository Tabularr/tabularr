<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * A version whose step worked out a MediaInfo value of every stored file again by its own copy of a
 * rule, and which changes nothing now.
 *
 * Steps 341, 342, and 344 took the start of a late clock off the lengths and the frames, and step
 * 346 stored the bitrate of each video track. A database from Tabularr 0.2.0-beta or earlier holds the
 * values MediaInfo gave, and step 348 stamps its files as waiting, so the background runner's
 * MediaInfoDerivationDuty works them out by {@see \App\MediaInfo\MediaInfoDerivation}, the one copy of
 * each rule, to the values these steps gave. Step 348 also adds the two bitrate columns step 346 added.
 * The version stays in the chain, because each version from the floor up has a step.
 */
final readonly class RetiredDerivationStep implements MigrationStep
{
    /** The versions whose step this stands in for. */
    public const array VERSIONS = [341, 342, 344, 346];

    public function __construct(private int $version) {}

    public function targetVersion(): int
    {
        return $this->version;
    }

    public function describe(): string
    {
        return 'Leaving the MediaInfo values for the background runner to work out';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        return Result::success('Step ' . $this->version . ' leaves the MediaInfo values to step 348 and the background runner.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
