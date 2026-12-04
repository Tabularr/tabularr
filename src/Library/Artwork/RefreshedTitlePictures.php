<?php

declare(strict_types=1);

namespace App\Library\Artwork;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\ValueObjects\ScanGates;

/**
 * Makes the pictures of the titles a Get Latest run covered asked about at their next look. Only a
 * run over particular folders does, because a run over a whole library is no sign that a picture of
 * one title changed.
 */
class RefreshedTitlePictures
{
    private readonly SqliteStatementRunner $sqliteStatementRunner;

    public function __construct(
        MainDatabase $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        LoggerInterface $logger,
        private readonly CachedTitleArtwork $artwork,
        private readonly ResultHandler $resultHandler,
    ) {
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultRead());
    }

    /** @param list<string> $paths the folders the run was narrowed to */
    public function askAgain(ScanGates $gates, array $paths): void
    {
        if (!$gates->forcePopulateServarr && $gates->forcedMediaServers === []) {
            return;
        }
        $titles = [];
        foreach ($paths as $path) {
            foreach ($this->titlesOf($path) as $id) {
                $titles[$id] = $id;
            }
            if (count($titles) > SettingsRegistry::MEDIA_ARTWORK_ASK_TITLES_MAX) {
                return;
            }
        }
        $this->artwork->askAgain(array_values($titles));
    }

    /**
     * The titles at, under, or around a folder.
     *
     * @return list<int>
     */
    private function titlesOf(string $path): array
    {
        $folder = rtrim(PathNormalizer::normalize($path), '/');
        if ($folder === '') {
            return [];
        }
        $rows = $this->sqliteStatementRunner->fetchAll(
            "SELECT id FROM media_titles WHERE title_path = :path OR (title_path > :from AND title_path < :before)
             UNION SELECT id FROM media_titles WHERE title_path <> '' AND :path > title_path || '/' AND :path < title_path || '0'
             LIMIT :most",
            [
                ':path'   => [$folder, SQLITE3_TEXT],
                ':from'   => [$folder . '/', SQLITE3_TEXT],
                ':before' => [$folder . '0', SQLITE3_TEXT],
                ':most'   => [SettingsRegistry::MEDIA_ARTWORK_ASK_TITLES_MAX + 1, SQLITE3_INTEGER],
            ],
            'titles of a folder',
            LogCategory::forClass(self::class),
        )->log($this->resultHandler, __METHOD__);

        return array_map(static fn(array $row): int => RowCast::int($row['id'] ?? null), $rows->isSuccess() ? array_values($rows->getValue()) : []);
    }
}
