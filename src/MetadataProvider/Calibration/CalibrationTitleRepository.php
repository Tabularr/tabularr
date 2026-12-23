<?php

declare(strict_types=1);

namespace App\MetadataProvider\Calibration;

use App\Config\Model\MediaKind;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\Core\Utils\TitleNormalizer;
use App\MediaManager\MediaManagerWinningRow;
use App\MetadataProvider\Matching\MatchEvidence;
use App\MetadataProvider\Repositories\MatchEvidenceRepository;

/**
 * Reads the movie and series titles a matcher calibration grades, with what their files say
 * through {@see MatchEvidenceRepository}.
 *
 * Only titles with a file that is not deleted are read, because the matcher works from files.
 * The original language and title come from the media manager's winning row, as a stratum and
 * as the Localized name style's source, never as an answer.
 */
class CalibrationTitleRepository
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly MatchEvidenceRepository $evidence,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultRead());
    }

    /**
     * The movie and series library paths that are not deleted, by id.
     *
     * @return Result<array<int, string>>
     */
    public function libraryPaths(): Result
    {
        $kinds = SqlFragment::inList('media_type', [MediaKind::Movie->value, MediaKind::Series->value], new SqlPlaceholderAllocator());
        $rows = $this->runner->fetchAll(
            'SELECT id, path FROM library_paths WHERE deleted_at IS NULL AND ' . $kinds->sql . ' ORDER BY path',
            $kinds->bindings,
            'calibration library paths',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $paths = [];
        foreach ($rows->getValue() as $row) {
            $paths[RowCast::int($row['id'] ?? null)] = rtrim(RowCast::string($row['path'] ?? null), '/');
        }

        return Result::successWithArray($paths, 'Library paths read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Every movie and series title with a file, and the stratum it falls in, under the given
     * library path or under every one when the path is ''.
     *
     * @param array<int, string> $libraryPaths
     * @return Result<list<array{id: int, stratum: string}>>
     */
    public function strata(array $libraryPaths, string $underPath): Result
    {
        $allocator = new SqlPlaceholderAllocator();
        $kinds = SqlFragment::inList('mt.kind', [MediaKind::Movie->titleKind(), MediaKind::Series->titleKind()], $allocator);
        $out = [];
        $read = $this->runner->fetchUntil(
            /* bulk-read-allow: four short columns per movie and series title, tens of thousands on a large library, streamed */
            /* sql-identifier: the winning row subquery is a literal built from constants */
            'SELECT mt.id, mt.kind, mt.title_path, mt.release_year, st.original_language
               FROM media_titles mt
               LEFT JOIN mediamanager_titles st ON st.id = ' . MediaManagerWinningRow::titleWinningIdSubquery('mt.id') . '
              WHERE ' . $kinds->sql . '
                AND EXISTS (SELECT 1 FROM media_items mi JOIN media_files mf ON mf.media_item_id = mi.id AND mf.deleted_at IS NULL
                             WHERE mi.media_title_id = mt.id)',
            $kinds->bindings,
            'calibration strata',
            static function (array $row) use (&$out, $libraryPaths, $underPath): bool {
                $titlePath = RowCast::string($row['title_path'] ?? null);
                $libraryPath = self::libraryPathOf($titlePath, $libraryPaths);
                if ($libraryPath === '' || ($underPath !== '' && $libraryPath !== $underPath)) {
                    return true;
                }
                $year = RowCast::nullableInt($row['release_year'] ?? null);
                $out[] = [
                    'id'      => RowCast::int($row['id'] ?? null),
                    'stratum' => CalibrationSampler::stratum(
                        RowCast::string($row['kind'] ?? null),
                        $libraryPath,
                        $year === null ? null : intdiv($year, 10) * 10,
                        RowCast::nullableString($row['original_language'] ?? null) ?? '',
                    ),
                ];

                return true;
            },
            LogCategory::forClass(self::class),
        );
        if ($read->isFailure()) {
            return $read;
        }
        usort($out, static fn(array $a, array $b): int => $a['id'] <=> $b['id']);

        return Result::successWithArray($out, 'Calibration strata read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The given titles with their evidence, in id order.
     *
     * @param list<int> $titleIds
     * @param array<int, string> $libraryPaths
     * @return Result<list<CalibrationTitle>>
     */
    public function titles(array $titleIds, array $libraryPaths): Result
    {
        if ($titleIds === []) {
            return Result::successWithArray([], 'No titles to read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $in = SqlFragment::inList('mt.id', $titleIds, new SqlPlaceholderAllocator());
        $rows = $this->runner->fetchAll(
            /* sql-identifier: the winning row subquery is a literal built from constants */
            'SELECT mt.id, mt.kind, mt.title_path, mt.title, mt.release_year, st.original_language, st.original_title
               FROM media_titles mt
               LEFT JOIN mediamanager_titles st ON st.id = ' . MediaManagerWinningRow::titleWinningIdSubquery('mt.id') . '
              WHERE ' . $in->sql . ' ORDER BY mt.id',
            $in->bindings,
            'calibration titles',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $kinds = [];
        foreach ($rows->getValue() as $row) {
            $kind = MediaKind::fromTitleKind(RowCast::nullableString($row['kind'] ?? null));
            if ($kind !== null) {
                $kinds[RowCast::int($row['id'] ?? null)] = $kind;
            }
        }
        $evidence = $this->evidence->evidence($kinds);
        if ($evidence->isFailure()) {
            return $evidence;
        }

        $titles = [];
        foreach ($rows->getValue() as $row) {
            $id = RowCast::int($row['id'] ?? null);
            $kind = MediaKind::fromTitleKind(RowCast::nullableString($row['kind'] ?? null));
            if ($kind === null) {
                continue;
            }
            $titlePath = RowCast::string($row['title_path'] ?? null);
            $name = RowCast::string($row['title'] ?? null);
            $original = trim(RowCast::nullableString($row['original_title'] ?? null) ?? '');
            $titles[] = new CalibrationTitle(
                $id,
                $kind,
                $titlePath,
                self::libraryPathOf($titlePath, $libraryPaths),
                RowCast::nullableInt($row['release_year'] ?? null),
                RowCast::nullableString($row['original_language'] ?? null) ?? '',
                $original !== '' && TitleNormalizer::normalize($original) !== TitleNormalizer::normalize($name) ? $original : '',
                $evidence->getValue()[$id] ?? new MatchEvidence(),
            );
        }

        return Result::successWithArray($titles, 'Calibration titles read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The longest library path a title path sits under, '' for none.
     *
     * @param array<int, string> $libraryPaths
     */
    public static function libraryPathOf(string $titlePath, array $libraryPaths): string
    {
        $best = '';
        foreach ($libraryPaths as $path) {
            if (str_starts_with($titlePath, $path . '/') && strlen($path) > strlen($best)) {
                $best = $path;
            }
        }

        return $best;
    }
}
