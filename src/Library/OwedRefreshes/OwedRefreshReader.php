<?php

declare(strict_types=1);

namespace App\Library\OwedRefreshes;

use App\Core\Database\Migration\OwedRefresh;
use App\Core\Database\Migration\OwedRefreshCatalog;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Notices\NoticeKind;
use App\Core\Notices\NoticeRepository;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\StoredJsonProblem;
use App\Library\Libraries\LibraryRepository;

/**
 * Reads the refreshes an upgrade left owed, against the libraries that exist now.
 *
 * A library deleted since the upgrade, or left with no path, is dropped from a row when it is
 * read, and a row with no library left is not open. A row whose declaring step is gone is
 * ignored. When nothing is owed the read costs one query of the small `notices` table.
 */
class OwedRefreshReader
{
    private const string CATEGORY = self::class;

    public function __construct(
        private readonly NoticeRepository  $notices,
        private readonly LibraryRepository $libraryRepository,
        private readonly OwedRefreshCatalog $catalog,
        private readonly ResultHandler $resultHandler,
    ) {}

    /** @return Result<OpenOwedRefreshes> */
    public function open(): Result
    {
        $owedResult = $this->owedLibraryIds()->log($this->resultHandler, __METHOD__);
        if ($owedResult->isFailure()) {
            return $owedResult;
        }
        $owed = $owedResult->getValue();
        if ($owed === []) {
            return Result::successWithObject(new OpenOwedRefreshes([], []), 'No refresh is owed.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $librariesResult = $this->liveLibraries();
        if ($librariesResult->isFailure()) {
            return $librariesResult;
        }
        $libraries = $librariesResult->getValue();

        $catalog = $this->catalog->byKey();
        $open = [];
        foreach ($owed as $key => $libraryIds) {
            $names = [];
            foreach ($libraries as $libraryId => $library) {
                if (in_array($libraryId, $libraryIds, true)) {
                    $names[$libraryId] = $library['name'];
                }
            }
            if ($names !== []) {
                $open[] = new OpenOwedRefresh($catalog[$key], $names);
            }
        }

        return Result::successWithObject(
            new OpenOwedRefreshes($open, array_keys($libraries)),
            sprintf('%s refreshes are owed.', CountFormatter::format(count($open))),
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * The library ids each row the user has not dismissed names, keyed on its key, in
     * migration step order. Only rows whose declaring step still exists are listed.
     *
     * @return Result<array<string, list<int>>>
     */
    public function owedLibraryIds(): Result
    {
        $rowsResult = $this->notices->all(NoticeKind::Refresh);
        if ($rowsResult->isFailure()) {
            return $rowsResult;
        }
        $rows = $rowsResult->getValue();

        // No refresh row, the common case, leaves the step catalog unbuilt.
        $owed = [];
        $problems = [];
        foreach ($rows === [] ? [] : array_keys($this->catalog->byKey()) as $key) {
            $notice = $rows[$key] ?? null;
            if ($notice === null || $notice->dismissedAt !== null) {
                continue;
            }
            $owed[$key] = OwedRefresh::decodeLibraryIds($notice->payloadJson, $problem);
            if ($problem !== null) {
                $problems[] = StoredJsonProblem::row('notices', 'payload_json', $notice->kind->prefix() . $notice->key, $problem, 'no owed libraries');
            }
        }

        return Result::successWithArray($owed, $problems === [] ? sprintf('%s owed refresh rows read.', CountFormatter::format(count($owed))) : implode(' ', $problems), $problems === [] ? LogLevel::Debug : LogLevel::Warning)
            ->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * Every live library that has a path, keyed on its id, in name order.
     *
     * @return Result<array<int, array{name: string, paths: list<string>}>>
     */
    public function liveLibraries(): Result
    {
        $listResult = $this->libraryRepository->listLibrariesWithPaths();
        if ($listResult->isFailure()) {
            return $listResult;
        }

        $libraries = [];
        foreach ($listResult->getValue() as $library) {
            $paths = [];
            foreach (is_array($library['paths'] ?? null) ? $library['paths'] : [] as $path) {
                $value = is_array($path) ? Cast::toString($path['path'] ?? '') : '';
                if ($value !== '') {
                    $paths[] = $value;
                }
            }
            if ($paths === []) {
                continue;
            }
            $libraries[Cast::toInt($library['id'] ?? 0)] = [
                'name'  => Cast::toString($library['name'] ?? ''),
                'paths' => $paths,
            ];
        }

        return Result::successWithArray($libraries, sprintf('%s live libraries read.', CountFormatter::format(count($libraries))), LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::CATEGORY));
    }
}
