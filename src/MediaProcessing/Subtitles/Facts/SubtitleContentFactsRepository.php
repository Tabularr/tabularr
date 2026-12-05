<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Facts;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageDetection;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageEvidence;

/**
 * Keeps each subtitle's {@see SubtitleContentFacts} in `runtime.cache_subtitle_content_facts`
 * by the hash of its whole content, with the language its text reads as in the `language`
 * columns, which are empty for a subtitle whose text was not read, and what each
 * {@see SubtitleContentCheck} found in `findings_json`.
 *
 * A page reads every row it draws in one query per chunk, so drawing never opens a subtitle
 * file. A row that carries another rules key than the reader's is no answer, because the
 * cleaner's patterns or the facts changed since it was read. runtime.db may lose the table,
 * and a lost row is read again from the file.
 */
class SubtitleContentFactsRepository
{
    /** Hashes bound in one query, below SQLite's limit of bound values. */
    private const int CHUNK = 500;

    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $database, LoggerInterface $logger, SqliteRunnerFactory $factory)
    {
        $this->runner = $factory->createStatementRunner($database->getDb(), $logger);
    }

    /**
     * The facts kept under the rules key for each hash that has them. A hash without current
     * facts is absent from the answer.
     *
     * @param list<string> $hashes
     * @return Result<array<string, SubtitleContentFacts>>
     */
    public function find(array $hashes, string $rulesKey): Result
    {
        $found = [];
        foreach (array_chunk(array_values(array_unique($hashes)), self::CHUNK) as $chunk) {
            $params = [':rules_key' => [$rulesKey, SQLITE3_TEXT]];
            $placeholders = [];
            foreach ($chunk as $i => $hash) {
                $placeholders[] = ':h' . $i;
                $params[':h' . $i] = [$hash, SQLITE3_TEXT];
            }
            $rows = $this->runner->fetchAll(
                /* sql-identifier: the IN list is only bound placeholders */
                'SELECT content_hash, cue_count, first_start_ms, last_end_ms, clean_removals, clean_note, unreadable,
                    language, language_confidence, language_runner_up, language_runner_up_ratio, language_evidence, findings_json
                FROM runtime.cache_subtitle_content_facts
                WHERE rules_key = :rules_key AND content_hash IN (' . implode(', ', $placeholders) . ')',
                $params,
                __METHOD__,
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $found[RowCast::string($row['content_hash'])] = new SubtitleContentFacts(
                    RowCast::int($row['cue_count']),
                    RowCast::nullableInt($row['first_start_ms']),
                    RowCast::nullableInt($row['last_end_ms']),
                    RowCast::nullableInt($row['clean_removals']),
                    RowCast::string($row['clean_note']),
                    RowCast::string($row['unreadable']),
                    self::detection($row),
                    SubtitleContentFinding::listFromJson(RowCast::nullableString($row['findings_json'] ?? null)),
                );
            }
        }

        return Result::successWithArray($found);
    }

    /**
     * The language a kept row says its text reads as, or null when the row kept none, as for a
     * subtitle whose cues could not be read.
     *
     * @param array<string, mixed> $row
     */
    private static function detection(array $row): ?LanguageDetection
    {
        $evidence = LanguageEvidence::tryFrom(RowCast::string($row['language_evidence'] ?? ''));
        if ($evidence === null) {
            return null;
        }

        return new LanguageDetection(
            RowCast::nullableString($row['language'] ?? null),
            RowCast::float($row['language_confidence'] ?? 0.0),
            RowCast::nullableString($row['language_runner_up'] ?? null),
            RowCast::float($row['language_runner_up_ratio'] ?? 0.0),
            $evidence,
        );
    }

    /**
     * Deletes the facts kept under every key from `$from` up to but not including `$to` except
     * `$keep`, which {@see SubtitleContentFactsService} asks for with the range of a rewritten file's
     * version keys when it keeps a new version, so the file's older versions leave no rows behind.
     * The range reads the primary key, so the delete reads only the rows it deletes.
     *
     * @return Result<int> how many rows it deleted
     */
    public function deleteBetween(string $from, string $to, string $keep): Result
    {
        return $this->runner->execute(
            'DELETE FROM runtime.cache_subtitle_content_facts WHERE content_hash >= :from AND content_hash < :to AND content_hash <> :keep',
            [':from' => [$from, SQLITE3_TEXT], ':to' => [$to, SQLITE3_TEXT], ':keep' => [$keep, SQLITE3_TEXT]],
            __METHOD__,
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Keeps the facts of one content, replacing what an earlier reading kept.
     *
     * @return Result<int>
     */
    public function save(string $hash, string $rulesKey, SubtitleContentFacts $facts, int $readAt): Result
    {
        $language = $facts->language;

        return $this->runner->execute(
            'INSERT INTO runtime.cache_subtitle_content_facts
                (content_hash, rules_key, cue_count, first_start_ms, last_end_ms, clean_removals, clean_note, unreadable,
                 language, language_confidence, language_runner_up, language_runner_up_ratio, language_evidence, findings_json, read_at)
            VALUES (:hash, :rules_key, :cues, :first, :last, :removals, :note, :unreadable,
                :language, :confidence, :runner_up, :ratio, :evidence, :findings, :read_at)
            ON CONFLICT(content_hash) DO UPDATE SET rules_key = excluded.rules_key, cue_count = excluded.cue_count,
                first_start_ms = excluded.first_start_ms, last_end_ms = excluded.last_end_ms,
                clean_removals = excluded.clean_removals, clean_note = excluded.clean_note,
                unreadable = excluded.unreadable, language = excluded.language,
                language_confidence = excluded.language_confidence, language_runner_up = excluded.language_runner_up,
                language_runner_up_ratio = excluded.language_runner_up_ratio, language_evidence = excluded.language_evidence,
                findings_json = excluded.findings_json, read_at = excluded.read_at',
            [
                ':hash' => [$hash, SQLITE3_TEXT],
                ':rules_key' => [$rulesKey, SQLITE3_TEXT],
                ':cues' => [$facts->cueCount, SQLITE3_INTEGER],
                ':first' => [$facts->firstStartMs, $facts->firstStartMs === null ? SQLITE3_NULL : SQLITE3_INTEGER],
                ':last' => [$facts->lastEndMs, $facts->lastEndMs === null ? SQLITE3_NULL : SQLITE3_INTEGER],
                ':removals' => [$facts->cleanRemovals, $facts->cleanRemovals === null ? SQLITE3_NULL : SQLITE3_INTEGER],
                ':note' => [$facts->cleanNote, SQLITE3_TEXT],
                ':unreadable' => [$facts->unreadable, SQLITE3_TEXT],
                ':language' => [$language?->language, $language?->language === null ? SQLITE3_NULL : SQLITE3_TEXT],
                ':confidence' => [$language?->confidence, $language === null ? SQLITE3_NULL : SQLITE3_FLOAT],
                ':runner_up' => [$language?->runnerUp, $language?->runnerUp === null ? SQLITE3_NULL : SQLITE3_TEXT],
                ':ratio' => [$language?->runnerUpRatio, $language === null ? SQLITE3_NULL : SQLITE3_FLOAT],
                ':evidence' => [$language?->evidence->value, $language === null ? SQLITE3_NULL : SQLITE3_TEXT],
                ':findings' => [SubtitleContentFinding::toJson($facts->findings), SQLITE3_TEXT],
                ':read_at' => [$readAt, SQLITE3_INTEGER],
            ],
            __METHOD__,
            LogCategory::forClass(self::class),
        );
    }
}
