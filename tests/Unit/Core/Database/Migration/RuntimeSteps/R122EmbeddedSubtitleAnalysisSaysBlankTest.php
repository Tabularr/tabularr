<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R122EmbeddedSubtitleAnalysisSaysBlank;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\MediaProcessing\Subtitles\Analysis\Embedded\EmbeddedSubtitleAnalysis;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/Core/Database/Migration/RuntimeSteps/R122EmbeddedSubtitleAnalysisSaysBlank.php
 *
 * An update keeps every embedded subtitle analysis an earlier version saved: its `placeholder`
 * becomes `blank`, so the Track Editor still reads the track as read rather than as a track that
 * could not be read, and an analysis already saying `blank` stays as it is.
 */
final class R122EmbeddedSubtitleAnalysisSaysBlankTest extends TestCase
{
    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        self::assertTrue($this->db->exec("ATTACH DATABASE ':memory:' AS runtime"));
        self::assertTrue($this->db->exec('CREATE TABLE "runtime"."cache_embedded_subtitle_analyses" (media_file_id INTEGER NOT NULL, track_key TEXT NOT NULL,
            cache_key TEXT NOT NULL, payload_json TEXT NOT NULL, PRIMARY KEY (media_file_id, track_key))'));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testAnAnalysisSavedBeforeTheStepSaysBlankAndReadsAgain(): void
    {
        $this->insert(4, 'text:uid:1', '{"track_key":"text:uid:1","format":"srt","signature":"s","ends":[3000],"dialogue":[],"dialogue_available":true,"readable_text":true,"placeholder":true,"language":null}');
        $this->insert(4, 'text:uid:2', '{"track_key":"text:uid:2","format":"srt","signature":"t","ends":[3500],"dialogue":[{"start":2000,"end":3500,"text":"h"}],"dialogue_available":true,"readable_text":true,"placeholder":false,"language":null}');
        $this->insert(5, 'text:uid:3', '{"track_key":"text:uid:3","format":"ass","signature":"u","ends":[4000],"dialogue":[],"dialogue_available":true,"readable_text":true,"blank":true,"language":null}');

        $applied = (new R122EmbeddedSubtitleAnalysisSaysBlank())->apply($this->db, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class));

        self::assertTrue($applied->isSuccess(), $applied->getMessage());
        self::assertSame([['text:uid:1', 1, null], ['text:uid:2', 0, null], ['text:uid:3', 1, null]], $this->rows(
            "SELECT track_key, json_extract(payload_json, '$.blank'), json_extract(payload_json, '$.placeholder') FROM runtime.cache_embedded_subtitle_analyses ORDER BY track_key",
        ));
        foreach ($this->rows('SELECT payload_json FROM runtime.cache_embedded_subtitle_analyses') as [$payload]) {
            $payload = RowCast::string($payload);
            self::assertNotNull(EmbeddedSubtitleAnalysis::fromArray(Json::decodeObjectOrEmpty($payload)), $payload);
        }
    }

    public function testARuntimeDatabaseWithoutTheTableHasNothingToConvert(): void
    {
        self::assertTrue($this->db->exec('DROP TABLE "runtime"."cache_embedded_subtitle_analyses"'));

        self::assertTrue((new R122EmbeddedSubtitleAnalysisSaysBlank())->apply($this->db, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());
    }

    private function insert(int $fileId, string $trackKey, string $payload): void
    {
        $statement = $this->db->prepare('INSERT INTO runtime.cache_embedded_subtitle_analyses VALUES (:file, :track, :cache, :payload)');
        self::assertNotFalse($statement);
        $statement->bindValue(':file', $fileId, SQLITE3_INTEGER);
        $statement->bindValue(':track', $trackKey, SQLITE3_TEXT);
        $statement->bindValue(':cache', 'k' . $fileId, SQLITE3_TEXT);
        $statement->bindValue(':payload', $payload, SQLITE3_TEXT);
        self::assertNotFalse($statement->execute());
        $statement->close();
    }

    /** @return list<list<mixed>> */
    private function rows(string $sql): array
    {
        $result = $this->db->query($sql);
        self::assertNotFalse($result);
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $rows[] = $row;
        }

        return $rows;
    }
}
