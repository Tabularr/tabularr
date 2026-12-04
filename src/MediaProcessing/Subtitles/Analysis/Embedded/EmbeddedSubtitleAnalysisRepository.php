<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Analysis\Embedded;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\Core\Utils\StoredJsonProblem;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextKey;

/** Bounded reads and one-row writes for analysis results keyed by source bytes and track identity. */
class EmbeddedSubtitleAnalysisRepository
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $database, private readonly LoggerInterface $logger, SqliteRunnerFactory $factory)
    {
        $this->runner = $factory->createStatementRunner($database->getDb(), $logger);
    }

    /** @return Result<array<string,EmbeddedSubtitleAnalysis>> */
    public function find(EmbeddedTextKey $key): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT track_key, payload_json FROM runtime.cache_embedded_subtitle_analyses
            WHERE media_file_id = :file_id AND cache_key = :cache_key',
            [':file_id' => [$key->mediaFileId, SQLITE3_INTEGER], ':cache_key' => [$key->directoryName(), SQLITE3_TEXT]],
            __METHOD__,
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $analysisResults = [];
        foreach ($rows->getValue() as $row) {
            $payloadJson = RowCast::string($row['payload_json']);
            $payload = trim($payloadJson) === '' ? [] : Json::decodeValue($payloadJson, $jsonError);
            if (!is_array($payload) || array_filter(array_keys($payload), is_int(...)) !== []) {
                $this->logger->debug(StoredJsonProblem::row('runtime.cache_embedded_subtitle_analyses', 'payload_json', $key->mediaFileId . ':track_key=' . RowCast::string($row['track_key'] ?? null) . ':cache_key=' . $key->directoryName(), $jsonError ?? 'Expected an array or object.', 'a cache miss'), LogCategory::forClass(self::class));
                $payload = [];
            }
            $payload = Cast::toStringKeyedArray($payload);
            $analysis = EmbeddedSubtitleAnalysis::fromArray($payload);
            if ($analysis !== null) {
                $analysisResults[$analysis->trackKey] = $analysis;
            }
        }
        return Result::successWithArray($analysisResults);
    }

    /** @return Result<int> */
    public function save(EmbeddedTextKey $key, EmbeddedSubtitleAnalysis $analysis): Result
    {
        $payloadJson = Json::encodeValue($analysis->toArray());
        if ($payloadJson === null) {
            return Result::invalidJsonFailure('Could not encode runtime.cache_embedded_subtitle_analyses.payload_json as JSON: ' . json_last_error_msg());
        }

        return $this->runner->execute(
            'INSERT INTO runtime.cache_embedded_subtitle_analyses (media_file_id, track_key, cache_key, payload_json)
            VALUES (:file_id, :track_key, :cache_key, :payload)
            ON CONFLICT(media_file_id, track_key) DO UPDATE SET cache_key = excluded.cache_key, payload_json = excluded.payload_json',
            [':file_id' => [$key->mediaFileId, SQLITE3_INTEGER], ':track_key' => [$analysis->trackKey, SQLITE3_TEXT],
                ':cache_key' => [$key->directoryName(), SQLITE3_TEXT], ':payload' => [$payloadJson, SQLITE3_TEXT]],
            __METHOD__,
            LogCategory::forClass(self::class),
        );
    }
}
