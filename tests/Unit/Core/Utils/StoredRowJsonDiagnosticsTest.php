<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Tasks\Jobs\TaskJob;
use PHPUnit\Framework\TestCase;
use Tests\Support\Json\JsonErrorText;
use Tests\Support\Logging\SpyLogger;

/** Row decoders carry a diagnostic until a caller with a logger consumes the fallback. */
final class StoredRowJsonDiagnosticsTest extends TestCase
{
    public function testRowCastCarriesItsProblemAndClearsItOnTheNextRead(): void
    {
        $problem = 'old problem';
        self::assertSame([], RowCast::jsonToMap('{broken', $problem));
        self::assertSame(JsonErrorText::of('{broken'), $problem);
        self::assertSame(['keep' => true], RowCast::jsonToMap('{"keep":true}', $problem));
        self::assertNull($problem);
        self::assertSame([], RowCast::jsonToMap(null, $problem));
        self::assertNull($problem);
    }

    public function testTaskJobKeepsEveryFallbackInOneWarningThatNamesEveryCorruptColumn(): void
    {
        $logger = new SpyLogger();
        $handler = new ResultHandler($logger);
        $result = TaskJob::fromRow(['id' => 812, 'options_json' => '{broken', 'target_paths_json' => 'false']);
        self::assertInstanceOf(Result::class, $result);
        self::assertSame([], $logger->messagesAt(LogLevel::Warning));
        $result->log($handler, __METHOD__);
        self::assertTrue($result->isSuccess());
        self::assertSame([], $result->getValue()->options);
        self::assertSame([], $result->getValue()->targetPaths);
        self::assertSame([
            'job_inputs.target_paths_json of row 812 is not valid JSON (Expected an array or object.); read as no target paths. '
            . 'jobs.options_json of row 812 is not valid JSON (' . JsonErrorText::of('{broken') . '); read as no options.',
        ], $logger->messagesAt(LogLevel::Warning));
        $result->log($handler, __METHOD__);
        self::assertCount(1, $logger->entries);
        self::assertSame('TaskJob', $logger->entries[0]['category']);
    }

    public function testValidTaskJobHasAnEmptyMessageAndLogsNothing(): void
    {
        $logger = new SpyLogger();
        $result = TaskJob::fromRow(['id' => 812, 'options_json' => '{"dry_run":true}']);
        self::assertInstanceOf(Result::class, $result);
        $result->log(new ResultHandler($logger), __METHOD__);
        self::assertTrue($result->isSuccess());
        self::assertTrue($result->getValue()->isDryRun());
        self::assertSame('', $result->getMessage());
        self::assertSame([], $logger->entries);
    }

    public function testRowCastCallerNamesTheTrackAndLogsItsEmptyMapOnce(): void
    {
        $logger = new SpyLogger();
        $result = \App\MediaInfo\Models\MediaInfoGeneral::fromRow(['id' => 90, 'extra_json' => '{broken']);
        self::assertInstanceOf(Result::class, $result);
        $result->log(new ResultHandler($logger), __METHOD__);
        self::assertTrue($result->isSuccess());
        self::assertSame([], $result->getValue()->extra);
        self::assertSame([
            'mediainfo_general_tracks.extra_json of row 90 is not valid JSON (' . JsonErrorText::of('{broken') . '); read as no extra fields.',
        ], $logger->messagesAt(LogLevel::Warning));
        self::assertCount(1, $logger->entries);
    }
}
