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
 * v182 to v183: a Plex title holds a banner only where its listing names one.
 *
 * A Plex sync before this version claimed a banner for every title, and Plex answers 404 for
 * the banner of a title whose listing names none. The claim leaves every Plex row here, and the
 * next walk of a section claims a banner again only for a title whose listing names one. A
 * section Plex has not scanned since is not walked again, which is why the rows change here.
 */
final class V183PlexBannerClaims implements MigrationStep
{
    /** The banner bit of \App\Library\Models\ArtworkFlags, which a migration keeps as written. */
    private const int BANNER = 2;

    public function targetVersion(): int
    {
        return 183;
    }

    public function describe(): string
    {
        return 'Dropping the banner every Plex title was said to hold';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $stmt = $db->prepare("UPDATE mediaserver_titles SET artwork_flags = artwork_flags & ~:banner
            WHERE service = 'plex' AND artwork_flags & :banner <> 0");
        if ($stmt === false) {
            return Result::databaseFailure('Failed preparing the Plex banner claim update: ' . $db->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }
        $stmt->bindValue(':banner', self::BANNER, SQLITE3_INTEGER);
        if ($stmt->execute() === false) {
            return Result::databaseFailure('Failed dropping the Plex banner claims: ' . $db->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Plex banner claims dropped.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
