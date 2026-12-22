<?php

declare(strict_types=1);

namespace App\Web\Repositories;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Files\TrashDirectoryNames;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\RecordKind;
use App\Core\RowReference;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\MediaServer\EpisodeOrders\KeptOrderRepository;
use App\MediaServer\EpisodeOrders\OrderWish;
use App\MediaServer\EpisodeOrders\OrderWishKind;
use App\MediaServer\EpisodeOrders\ServerShow;
use App\MetadataProvider\Calibration\CalibrationOptions;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\Tasks\System\SetEpisodeOrderSystemTask;

/**
 * The names the Task Monitor's Run info shows for the options of a run that hold rows only this
 * installation has, by their {@see RecordKind}: a title by its title, a file by its file name, and
 * a series with its episode order by the series title and the order's name, such as "Dragon Ball
 * Super: The Movie Database (Sagas)", a trash copy by its file name, and a calibration run as
 * "Run #N". An option that holds a JSON list reads as how many it holds, such as "2 replaced files".
 * A row that is gone reads {@see RowReference::goneLabel()}, as a library or a connection that is
 * gone does.
 */
final class RunInfoRecordNames
{
    /** What a series reads for each order the Set Episode Order dialog asks for by its kind rather than by an order's id. */
    public const array WISH_NAMES = [
        OrderWishKind::Best->value    => 'Closest Order',
        OrderWishKind::Pin->value     => 'TVDB as Now',
        OrderWishKind::Library->value => 'Library Default',
        OrderWishKind::Undo->value    => 'The Order Before Tabularr Changed It',
        OrderWishKind::Now->value     => 'The Order It Shows Now',
    ];

    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly KeptOrderRepository $keptOrders,
        private readonly ResultHandler $resultHandler,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger);
    }

    /**
     * The names of what each option of `$schema` that declares a {@see RecordKind} holds in
     * `$options`, by option key, in the order the option holds them. An option that holds nothing
     * is left out, and a read that fails leaves its option out, so Run info shows its ids.
     *
     * @param array<mixed> $schema The task's options, as its definition lists them.
     * @param array<string, mixed> $options The run's options.
     * @return array<string, list<string>>
     */
    public function of(array $schema, array $options): array
    {
        $names = [];
        foreach ($schema as $field) {
            if (!is_array($field)) {
                continue;
            }
            $kind = RecordKind::ofField($field);
            $key = Cast::toString($field['key'] ?? '');
            if ($kind === null || !array_key_exists($key, $options)) {
                continue;
            }
            if ($kind === RecordKind::Upgrades || $kind === RecordKind::TrashRows) {
                $count = self::listed($options[$key]);
                if ($count !== null) {
                    $names[$key] = [$kind === RecordKind::Upgrades
                        ? CountFormatter::withNoun($count, 'replaced file', 'replaced files')
                        : CountFormatter::withNoun($count, 'row', 'rows')];
                }
                continue;
            }
            if ($kind === RecordKind::CalibrationScope) {
                $scope = trim(Cast::toString($options[$key]));
                $named = $scope === '' ? null : $this->calibrationScope($scope);
                if ($named !== null) {
                    $names[$key] = [$named];
                }
                continue;
            }
            $items = self::items($options[$key]);
            if ($items === []) {
                continue;
            }
            $named = match ($kind) {
                RecordKind::Title       => $this->titles($items),
                RecordKind::MediaFile   => $this->files($items),
                RecordKind::SeriesOrder => $this->seriesOrders($items, Cast::toUniquePositiveIntList($options[SetEpisodeOrderSystemTask::OPTION_CONNECTION] ?? null)[0] ?? 0),
                RecordKind::TrashCopy   => $this->trashCopies($items),
                // A calibration run, the one kind left, because the lists are counted above.
                default                 => $this->calibrationRuns($items),
            };
            if ($named !== null) {
                $names[$key] = $named;
            }
        }

        return $names;
    }

    /**
     * Matcher Calibration's Title Scope in words: "A Sample of Titles", "Every Movie and Series", or
     * the folder of library path N for `path:N`, which reads {@see RowReference::LibraryFolder}'s
     * gone label where the path is gone. The scope is read as the task reads it, so `ALL` is every
     * title. A scope that is none of the three shows as it was typed, and null is a read that failed.
     */
    private function calibrationScope(string $typed): ?string
    {
        $scope = CalibrationOptions::scopeOf($typed);
        if ($scope === CalibrationOptions::SCOPE_SAMPLE) {
            return 'A Sample of Titles';
        }
        if ($scope === CalibrationOptions::SCOPE_ALL) {
            return 'Every Movie and Series';
        }
        $pathId = CalibrationOptions::libraryPathIdOf($scope);
        if ($pathId === null) {
            return $typed;
        }
        $paths = $this->read('SELECT id, path AS name FROM library_paths WHERE deleted_at IS NULL AND ', 'id', [$pathId], 'run info library paths');

        return $paths === null ? null : ($paths[$pathId] ?? RowReference::LibraryFolder->goneLabel());
    }

    /**
     * @param list<string> $items
     * @return list<string>|null
     */
    private function titles(array $items): ?array
    {
        $titles = $this->read('SELECT id, title AS name FROM media_titles WHERE ', 'id', self::ids($items), 'run info titles');

        return $titles === null ? null : array_map(static fn(string $item): string => $titles[(int) $item] ?? RowReference::Record->goneLabel(), $items);
    }

    /**
     * @param list<string> $items
     * @return list<string>|null
     */
    private function files(array $items): ?array
    {
        $paths = $this->read('SELECT id, file_path AS name FROM media_files WHERE ', 'id', self::ids($items), 'run info files');

        return $paths === null ? null : array_map(
            static fn(string $item): string => isset($paths[(int) $item]) ? PathNormalizer::baseName($paths[(int) $item]) : RowReference::Record->goneLabel(),
            $items,
        );
    }

    /**
     * @param list<string> $items
     * @return list<string>|null
     */
    private function calibrationRuns(array $items): ?array
    {
        $runs = $this->read('SELECT id, id AS name FROM "runtime"."metadataprovider_calibration_runs" WHERE ', 'id', self::ids($items), 'run info calibration runs');

        return $runs === null ? null : array_map(static fn(string $item): string => match (true) {
            !ctype_digit($item) || (int) $item < 1 => $item,
            isset($runs[(int) $item])              => 'Run #' . $item,
            default                                => RowReference::Record->goneLabel(),
        }, $items);
    }

    /**
     * @param list<string> $items
     * @return list<string>|null
     */
    private function trashCopies(array $items): ?array
    {
        $paths = $this->read('SELECT id, trash_path AS name FROM task_trash_copies WHERE ', 'id', self::ids($items), 'run info trash copies');

        return $paths === null ? null : array_map(
            static fn(string $item): string => isset($paths[(int) $item]) ? TrashDirectoryNames::withoutSuffix(PathNormalizer::baseName($paths[(int) $item])) : RowReference::Record->goneLabel(),
            $items,
        );
    }

    /**
     * Each series with its order, read as `<title id>=<order>`. An order named by its id takes the
     * name the media server gave it when Tabularr last read the series there, then the name of the
     * TMDB episode group Tabularr holds, then the name of its kind, such as "TVDB DVD".
     *
     * @param list<string> $items
     * @return list<string>|null
     */
    private function seriesOrders(array $items, int $connectionId): ?array
    {
        $wishes = [];
        foreach ($items as $item) {
            [$titleId, $wish] = [...explode('=', $item, 2), ''];
            $wishes[] = [(int) $titleId, OrderWish::of($wish), $item];
        }
        $titles = $this->read('SELECT id, title AS name FROM media_titles WHERE ', 'id', array_values(array_filter(array_column($wishes, 0), static fn(int $id): bool => $id > 0)), 'run info series');
        if ($titles === null) {
            return null;
        }

        $named = [];
        foreach ($wishes as [$titleId, $wish, $item]) {
            if ($wish === null || $titleId < 1) {
                $named[] = $item;
                continue;
            }
            $order = $wish->kind === OrderWishKind::Order ? $this->orderName($connectionId, $titleId, $wish->orderId) : self::WISH_NAMES[$wish->kind->value];
            $named[] = ($titles[$titleId] ?? RowReference::Record->goneLabel()) . ': ' . $order;
        }

        return $named;
    }

    /**
     * The name of one order of a series: the server's own while Tabularr's kept read of the series
     * there lists the order, then the name of the TMDB episode group Tabularr holds, then the kind
     * of order the id names, because a read that no longer lists an order names it only by its kind.
     */
    private function orderName(int $connectionId, int $titleId, string $orderId): string
    {
        $kept = $connectionId > 0 ? $this->keptOrders->find($connectionId, $titleId)->log($this->resultHandler, __METHOD__) : null;
        $show = $kept !== null && $kept->isSuccess() ? $kept->getValue()?->shows[0] ?? null : null;
        if ($show !== null && $show->offers($orderId)) {
            return $show->nameOf($orderId);
        }
        if (str_starts_with($orderId, ServerShow::GROUP_PREFIX)) {
            $group = $this->runner->fetchOne(
                // Only a TMDB episode group has such an id, so the provider needs no name here.
                "SELECT name FROM metadataprovider_episode_orders WHERE media_title_id = :title_id AND order_id = :order_id AND name <> ''",
                [':title_id' => [$titleId, SQLITE3_INTEGER], ':order_id' => [substr($orderId, strlen(ServerShow::GROUP_PREFIX)), SQLITE3_TEXT]],
                'run info episode group name',
                LogCategory::forClass(self::class),
            )->log($this->resultHandler, __METHOD__);
            $name = $group->isSuccess() ? RowCast::string($group->getValue()['name'] ?? null) : '';
            if ($name !== '') {
                return ExternalIdScheme::Tmdb->label() . ' ' . $name;
            }
        }

        return ServerShow::kindNameOf($orderId);
    }

    /**
     * The `name` column of the rows whose `$column` is one of `$ids`, by id, or null when the read
     * failed.
     *
     * @param list<int> $ids
     * @return array<int, string>|null
     */
    private function read(string $select, string $column, array $ids, string $label): ?array
    {
        $names = [];
        foreach (array_chunk(array_values(array_unique($ids)), SettingsRegistry::WATCH_HISTORY_LOOKUP_BATCH_SIZE) as $chunk) {
            $in = SqlFragment::inList($column, $chunk, new SqlPlaceholderAllocator());
            /* sql-identifier: $select is a literal of this class */
            $rows = $this->runner->fetchAll($select . $in->sql, $in->bindings, $label, LogCategory::forClass(self::class))->log($this->resultHandler, __METHOD__);
            if ($rows->isFailure()) {
                return null;
            }
            foreach ($rows->getValue() as $row) {
                $names[RowCast::int($row['id'] ?? null)] = RowCast::string($row['name'] ?? null);
            }
        }

        return $names;
    }

    /**
     * How many entries the JSON list an option holds has, or null for an empty option or one that
     * holds no JSON list, which Run info then shows as it is.
     */
    private static function listed(mixed $value): ?int
    {
        $list = is_array($value) ? $value : Json::decodeValue(Cast::toString($value), $error, false);

        return is_array($list) && array_is_list($list) && $list !== [] ? count($list) : null;
    }

    /**
     * The items an option holds, a list or a text of items separated by commas, without blanks.
     *
     * @return list<string>
     */
    private static function items(mixed $value): array
    {
        $parts = is_array($value) ? $value : explode(',', Cast::toString($value));

        return array_values(array_filter(array_map(static fn(mixed $part): string => trim(Cast::toString($part)), $parts), static fn(string $part): bool => $part !== ''));
    }

    /**
     * @param list<string> $items
     * @return list<int>
     */
    private static function ids(array $items): array
    {
        return array_values(array_filter(array_map(static fn(string $item): int => ctype_digit($item) ? (int) $item : 0, $items), static fn(int $id): bool => $id > 0));
    }
}
