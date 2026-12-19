<?php

declare(strict_types=1);

namespace App\MetadataProvider;

use App\Core\Utils\NameMark;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypes;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\MetadataProvider\Support\SearchMatchHold;

/**
 * Tells a task that writes files from a title's data whether the title is held back, because its
 * only match is one TMDB or TheTVDB found by searching its name, and which providers hold that
 * match. {@see SearchMatchHold} is the rule, and every file writer asks it through this service or
 * its SQL.
 *
 * A task asks once a title and keeps the answer for the run, because a run of thousands of
 * episodes reads one title many times. A failed read holds nothing back but fails the task's row,
 * so no file is written from a title the service could not judge.
 */
class SearchMatchHolds
{
    /**
     * Why a file of a held-back title is left as it is, with `{provider}` for the providers' names.
     * The Bulk Rename dialog says it in these words, and so does every task through the skip reason
     * of `SkipsSearchMatchedTitles`, which must be a literal of its own and which a test holds to
     * this one.
     */
    public const string REASON = 'The title\'s {provider} match must be confirmed first';

    /** Where the match is confirmed, the instruction that follows {@see REASON}. */
    public const string CONFIRM_WHERE = 'Confirm it in ' . NameMark::OPEN . 'Metadata Matches' . NameMark::CLOSE . ', in the ' . NameMark::OPEN . 'Edit' . NameMark::CLOSE . ' menu of the title\'s right-click menu, and run the task again';

    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultRead());
    }

    /**
     * The names of the providers whose search match is the title's only match, such as `TMDB`, in
     * the order of their connection types, or an empty list when its files may be written.
     *
     * @return Result<list<string>>
     */
    public function heldBy(int $titleId): Result
    {
        $rows = $this->runner->fetchAll(
            /* sql-identifier: SearchMatchHold builds static SQL over literal aliases and one placeholder */
            'SELECT h.service FROM (' . SearchMatchHold::heldServicesSql(':title_id') . ') h',
            [':title_id' => [$titleId, SQLITE3_INTEGER]],
            __METHOD__,
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $held = [];
        foreach ($rows->getValue() as $row) {
            $held[] = RowCast::string($row['service'] ?? null);
        }

        return Result::successWithArray(self::names($held));
    }

    /**
     * {@see heldBy()} of the title the library file `$mediaFileId` belongs to. A file with no title
     * is held back by nothing.
     *
     * @return Result<list<string>>
     */
    public function heldByFile(int $mediaFileId): Result
    {
        $title = $this->runner->fetchOne(
            'SELECT mi.media_title_id FROM media_files mf JOIN media_items mi ON mi.id = mf.media_item_id WHERE mf.id = :file_id',
            [':file_id' => [$mediaFileId, SQLITE3_INTEGER]],
            __METHOD__,
            LogCategory::forClass(self::class),
        );
        if ($title->isFailure()) {
            return $title;
        }
        $titleId = RowCast::int($title->getValue()['media_title_id'] ?? null);

        return $titleId > 0 ? $this->heldBy($titleId) : Result::successWithArray([]);
    }

    /**
     * {@see heldByFile()} of each file, keyed by its id, with no entry for a file that may be written.
     * Each title is read once.
     *
     * @param list<int> $mediaFileIds
     * @return Result<array<int, list<string>>>
     */
    public function heldFiles(array $mediaFileIds): Result
    {
        $held = [];
        $byTitle = [];
        foreach (array_chunk(array_values(array_unique($mediaFileIds)), 500) as $chunk) {
            $rows = $this->runner->fetchAll(
                'SELECT mf.id AS file_id, mi.media_title_id FROM media_files mf JOIN media_items mi ON mi.id = mf.media_item_id'
                . ' WHERE mf.id IN (SELECT value FROM json_each(:ids))',
                [':ids' => [Json::encodeValue($chunk) ?? '[]', SQLITE3_TEXT]],
                __METHOD__,
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $titleId = RowCast::int($row['media_title_id'] ?? null);
                if ($titleId < 1) {
                    continue;
                }
                if (!isset($byTitle[$titleId])) {
                    $names = $this->heldBy($titleId);
                    if ($names->isFailure()) {
                        return $names;
                    }
                    $byTitle[$titleId] = $names->getValue();
                }
                if ($byTitle[$titleId] !== []) {
                    $held[RowCast::int($row['file_id'] ?? null)] = $byTitle[$titleId];
                }
            }
        }

        return Result::successWithArray($held);
    }

    /**
     * The providers' names in the order the connection types list them, which keeps a message
     * the same from one run to the next.
     *
     * @param list<string> $services
     * @return list<string>
     */
    public static function names(array $services): array
    {
        $names = [];
        foreach (ConnectionRole::MetadataProvider->types() as $type) {
            if (in_array($type, $services, true)) {
                $names[] = ConnectionTypes::find($type)->label ?? $type;
            }
        }
        foreach ($services as $service) {
            $name = ConnectionTypes::find($service)->label ?? $service;
            if (!in_array($name, $names, true)) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * {@see REASON} for the providers named, with where to confirm the match, as the sentences the
     * Bulk Rename dialog shows on a file it leaves as it is.
     *
     * @param list<string> $names
     */
    public static function reasonText(array $names): string
    {
        return str_replace('{provider}', self::namesText($names), self::REASON) . NameMark::fromStars('. Confirm it in *Metadata Matches*, in the *Edit* menu of the title\'s right-click menu.');
    }

    /**
     * The providers' names as text, such as `TMDB` or `TMDB and TVDB`.
     *
     * @param list<string> $names
     */
    public static function namesText(array $names): string
    {
        return count($names) > 1
            ? implode(', ', array_slice($names, 0, -1)) . ' and ' . $names[count($names) - 1]
            : (string) ($names[0] ?? '');
    }
}
