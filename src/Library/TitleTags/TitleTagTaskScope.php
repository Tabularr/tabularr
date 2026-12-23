<?php

declare(strict_types=1);

namespace App\Library\TitleTags;

use App\Core\Database\LikePattern;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlBoundValues;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;

/** Resolves tag-aware task scope against current assignments at launch time. */
final class TitleTagTaskScope
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly ?HostPlatform $host = null,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $logger,
            SqliteRetryPolicy::defaultRead(),
        );
    }

    /**
     * @param list<string> $targetPaths
     * @param array<int|string, mixed> $required
     * @param array<int|string, mixed> $excluded
     * @param bool $wholeLibrary whether an empty $targetPaths means every library rather than nothing
     * @param array{0: string, 1: int}|null $page The page of the scope's files after the path given,
     *        in the order of their bytes, of at most the count given, or null for every file
     * @return Result<array{paths: list<string>, excluded: int}>
     */
    public function resolve(
        array $targetPaths,
        array $required,
        array $excluded,
        string $requiredMode,
        bool $wholeLibrary = false,
        ?array $page = null,
    ): Result {
        $requiredKeys = self::tagKeys($required);
        $excludedKeys = self::tagKeys($excluded);
        if ($requiredKeys === [] && $excludedKeys === []) {
            return Result::successWithArray(
                ['paths' => $targetPaths, 'excluded' => 0],
                'No title-tag task scope configured.',
                LogLevel::Debug,
            );
        }

        $bindings = [];
        $pathPredicates = [];
        foreach ($targetPaths as $index => $targetPath) {
            // A backslash separates folders on Windows alone, and elsewhere a folder's name may hold one.
            $path = PathNormalizer::toUnix(trim($targetPath), $this->host);
            if ($path === '') {
                continue;
            }
            $exact = ':target_' . $index;
            $prefix = ':prefix_' . $index;
            $pathPredicates[] = "(mf.file_path = {$exact} COLLATE NOCASE OR mf.file_path LIKE {$prefix} ESCAPE '\\' COLLATE NOCASE)";
            $bindings[$exact] = [$path, SQLITE3_TEXT];
            $bindings[$prefix] = [LikePattern::escape(rtrim($path, '/')) . '/%', SQLITE3_TEXT];
        }
        if ($pathPredicates === [] && !$wholeLibrary) {
            return Result::successWithArray(['paths' => [], 'excluded' => 0], 'No task target paths.', LogLevel::Debug);
        }

        $tagPredicates = [];
        $names = new SqlPlaceholderAllocator();
        if ($requiredKeys !== []) {
            $requiredRun = SqlBoundValues::of($requiredKeys, $names, SQLITE3_TEXT);
            $bindings += $requiredRun->bindings;
            $operator = $requiredMode === 'all' ? '=' : '>=';
            $threshold = $requiredMode === 'all' ? count($requiredKeys) : 1;
            $tagPredicates[] = "(SELECT COUNT(DISTINCT required_tag.tag_key)
                FROM media_title_tags required_assignment
                JOIN tags required_tag ON required_tag.id = required_assignment.tag_id
               WHERE required_assignment.media_title_id = mi.media_title_id
                 AND required_tag.tag_key IN ({$requiredRun->sql})) {$operator} {$threshold}";
        }
        if ($excludedKeys !== []) {
            $excludedRun = SqlBoundValues::of($excludedKeys, $names, SQLITE3_TEXT);
            $bindings += $excludedRun->bindings;
            $tagPredicates[] = "NOT EXISTS (
                SELECT 1 FROM media_title_tags excluded_assignment
                JOIN tags excluded_tag ON excluded_tag.id = excluded_assignment.tag_id
               WHERE excluded_assignment.media_title_id = mi.media_title_id
                 AND excluded_tag.tag_key IN ({$excludedRun->sql})
            )";
        }

        $paged = $page !== null;
        if ($paged) {
            $bindings[':after_path'] = [$page[0], SQLITE3_TEXT];
            $bindings[':page_limit'] = [$page[1], SQLITE3_INTEGER];
        }
        /* sql-identifier: two runs of named placeholders, one per bound tag key */
        $rows = $this->runner->fetchAll(
            'SELECT /* bulk-read-allow: the file paths of one task scope, read by the task worker */ DISTINCT mf.file_path
               FROM media_files mf
               JOIN media_items mi ON mi.id = mf.media_item_id
              WHERE mf.deleted_at IS NULL
                AND (' . ($pathPredicates === [] ? '1' : implode(' OR ', $pathPredicates)) . ')
                AND ' . implode(' AND ', $tagPredicates)
                . ($paged ? ' AND mf.file_path > :after_path ORDER BY mf.file_path LIMIT :page_limit' : ' ORDER BY mf.file_path COLLATE NOCASE'),
            $bindings,
            'resolve',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        $paths = [];
        foreach ($rows->getValue() as $row) {
            $path = RowCast::string($row['file_path'] ?? null);
            if ($path !== '') {
                $paths[] = $path;
            }
        }

        return Result::successWithArray(
            ['paths' => $paths, 'excluded' => max(0, count($targetPaths) - count($paths))],
            sprintf('Resolved %s from the current title-tag scope.', CountFormatter::withNoun(count($paths), 'file', 'files')),
            LogLevel::Debug,
        );
    }

    /**
     * @param array<int|string, mixed> $raw
     * @return list<string>
     */
    private static function tagKeys(array $raw): array
    {
        $keys = [];
        foreach ($raw as $value) {
            foreach (preg_split('/\s*,\s*/', Cast::toString($value)) ?: [] as $key) {
                $normalized = strtolower(trim($key));
                if ($normalized !== '') {
                    $keys[$normalized] = $normalized;
                }
            }
        }
        return array_values($keys);
    }
}
