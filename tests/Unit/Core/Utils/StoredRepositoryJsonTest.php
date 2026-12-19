<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteResultSet;
use App\Core\Database\SqliteStatement;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextKey;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/** Corrupt repository payloads produce a diagnostic before their existing fallback is returned. */
final class StoredRepositoryJsonTest extends TestCase
{
    /** @return iterable<string, array{class-string, string, list<mixed>, string, array<string, mixed>|list<array<string, mixed>>, mixed}> */
    public static function readers(): iterable
    {
        yield 'distinct filter values' => [\App\Web\Repositories\DistinctFilterValueRepository::class, 'fetchDistinctJsonTextArrayValues', ['media_titles', 'genres_json', 20], 'fetchAll', [['genres_json' => '{broken']], ['values' => [], 'over_limit' => false, 'limit' => 20]];
        yield 'file result values' => [\App\Tasks\Results\TaskResultRepository::class, 'getResultsForJob', [1, [5]], 'fetchAll', [['job_file_id' => 9, 'media_file_id' => 5, 'state' => 3, 'group_data_json' => '{}', 'file_data_json' => '{broken', 'matched' => null]], [5 => ['group_values' => [], 'file_values' => [], 'group_label' => null, 'matched' => null, 'state' => \App\Tasks\Results\TaskResultState::NotRecorded, 'report_summary' => '']]];
        yield 'track title formats' => [\App\MediaTable\Presets\UiPresetRepository::class, 'getTrackTitleFormats', [], 'fetchAll', [['config_json' => '{broken']], []];
        yield 'preset snapshot' => [\App\Tasks\Jobs\TaskJobRepository::class, 'presetSnapshotOptions', [1], 'fetchOne', ['options_json' => '{broken'], []];
        yield 'run settings' => [\App\Tasks\Execution\History\JobSettingsRepository::class, 'forJob', [1], 'fetchOne', ['settings_json' => '{broken'], []];
        yield 'group result values' => [\App\Tasks\Results\TaskResultRepository::class, 'findGroupValues', [1, 'group'], 'fetchOne', ['data_json' => '{broken'], []];
        yield 'embedded analysis' => [\App\MediaProcessing\Subtitles\Analysis\Embedded\EmbeddedSubtitleAnalysisRepository::class, 'find', [new EmbeddedTextKey(1, 2, 3)], 'fetchAll', [['payload_json' => '{broken']], []];
        yield 'remote tag mirror' => [\App\Library\TitleTags\Remote\TitleTagSatelliteMirror::class, 'mediaManagerTagsByRemoteId', [1], 'fetchAll', [['remote_id' => '5', 'tags_json' => '{broken']], [5 => []]];
        yield 'tag rule dependencies' => [\App\Library\TitleTags\TitleTagRepository::class, 'ruleNamesMatchingTagKey', ['tag'], 'fetchAll', [['name' => 'Rule', 'conditions_json' => '{broken']], []];
        yield 'policy configuration' => [\App\Library\TitleTags\TitleTagPolicyService::class, 'listPolicies', [], 'fetchAll', [['config_json' => '{broken']], [['config_json' => '{broken', 'tag_ids' => [], 'config' => []]]];
    }

    /**
     * @param class-string $class
     * @param list<mixed> $arguments
     * @param array<string, mixed>|list<array<string, mixed>> $payload
     */
    #[DataProvider('readers')]
    public function testMalformedStoredPayloadIsReported(string $class, string $method, array $arguments, string $fetch, array $payload, mixed $expected): void
    {
        $logger = new SpyLogger();
        $database = self::createStub(SqliteConnection::class);
        $statement = self::createStub(SqliteStatement::class);
        $rows = self::createStub(SqliteResultSet::class);
        $rows->method($fetch === 'fetchOne' ? 'fetchArray' : 'fetchAll')->willReturn($payload);
        if ($fetch === 'fetchOne') {
            // A reader that reads one row may read its list items after it, as findGroupValues
            // does, and finds none here, so only the row's payload is malformed.
            $rows->method('fetchAll')->willReturn([]);
        }
        $statement->method('execute')->willReturn($rows);
        $database->method('prepare')->willReturn($statement);
        $runner = new SqliteStatementRunner($database, $logger);
        $reflection = new \ReflectionClass($class);
        $subject = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('logger')->setValue($subject, $logger);
        $runnerProperty = $reflection->hasProperty('runner') ? 'runner' : 'sqliteStatementRunner';
        $reflection->getProperty($runnerProperty)->setValue($subject, $runner);
        if ($reflection->hasProperty('resultHandler')) {
            $reflection->getProperty('resultHandler')->setValue($subject, new ResultHandler($logger));
        }
        if ($reflection->hasProperty('taskRegistry')) {
            $reflection->getProperty('taskRegistry')->setValue($subject, new \App\Tasks\Execution\TaskRegistry());
        }

        $result = $reflection->getMethod($method)->invokeArgs($subject, $arguments);
        self::assertInstanceOf(Result::class, $result);
        self::assertTrue($result->isSuccess());
        self::assertSame($expected, $result->getValue());
        $errors = $logger->messagesAt($class === \App\MediaProcessing\Subtitles\Analysis\Embedded\EmbeddedSubtitleAnalysisRepository::class ? \App\Core\Models\LogLevel::Debug : \App\Core\Models\LogLevel::Warning);
        self::assertCount(1, $errors);
        self::assertStringContainsString('Syntax error', $errors[0]);
    }
}
