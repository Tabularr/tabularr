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
 * A version whose step brought a template's fix to the unchanged copies saved before Tabularr 0.1.0-beta,
 * and which changes nothing now.
 *
 * Steps 251, 256, 260, 263, 265, 275, and 277 rewrote unchanged copies of Tabularr Default and of the
 * column templates by the text of each earlier form. Every released version's database is at schema 288
 * or later, so none of them ever runs on one. A database an earlier build of Tabularr made still takes
 * its template's present form, because step 348 recognizes a copy at any form a template had and
 * {@see \App\Web\Services\TemplateCopyFollow} brings it up to its template. The version stays in the
 * chain, because each version from the floor up has a step.
 */
final readonly class RetiredTemplateCopyStep implements MigrationStep
{
    /** The versions whose step this stands in for. */
    public const array VERSIONS = [251, 256, 260, 263, 265, 275, 277];

    public function __construct(private int $version) {}

    public function targetVersion(): int
    {
        return $this->version;
    }

    public function describe(): string
    {
        return 'Leaving the saved presets for a later step';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        return Result::success('Step ' . $this->version . ' leaves the saved presets to step 348.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
