<?php

declare(strict_types=1);

namespace Tests\Support\Web;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Utils\ResultHandler;
use App\Library\Merge\MediaTitleOwedMergeRepository;
use App\MetadataProvider\Repositories\MetadataProviderTitleRepository;
use App\Web\Services\TitleProviderCredits;
use PHPUnit\Framework\MockObject\Stub;
use Tests\Support\Logging\SpyLogger;

/**
 * Builds the detail band's provider credits over a database of the caller's, or over an empty
 * metadata provider table for a test that holds no metadata provider.
 */
final class TitleProviderCreditsFactory
{
    public static function withoutProviders(MainDatabase&Stub $main): TitleProviderCredits
    {
        $db = new SqliteConnection(':memory:');
        $db->exec('CREATE TABLE connections (id INTEGER PRIMARY KEY, config_key TEXT, type TEXT, deleted_at TEXT)');
        $db->exec('CREATE TABLE metadataprovider_titles (media_title_id INTEGER, connection_id INTEGER, provider_id TEXT, fetched_at TEXT)');
        $main->method('getDb')->willReturn($db);

        return self::over($main);
    }

    public static function over(MainDatabase $main): TitleProviderCredits
    {
        $logger = new SpyLogger();
        $factory = new SqliteRunnerFactory();

        return new TitleProviderCredits(
            new MetadataProviderTitleRepository($main, $logger, $factory, new MediaTitleOwedMergeRepository($main, $logger, $factory)),
            new ResultHandler($logger),
        );
    }
}
