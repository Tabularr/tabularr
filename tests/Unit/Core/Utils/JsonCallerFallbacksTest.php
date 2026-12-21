<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Malformed optional inputs retain the caller's literal, empty, or failure interpretation. */
final class JsonCallerFallbacksTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @return iterable<string, array{class-string, string, list<mixed>, mixed, bool}> */
    public static function callers(): iterable
    {
        yield 'LaneSupervisor progress' => [\App\Library\Scanner\Parallel\LaneSupervisor::class, 'applyEvent', [[], '{broken', static function (): void {}], [], true];
        yield 'AppSettingsRepository raw JSON setting' => [\App\Config\AppSettingsRepository::class, 'castValue', ['{broken', 'json', 'example'], '{broken', true];
        yield 'ServarrItemReconcile stored tags' => [\App\Connections\Servarr\Sync\ServarrItemReconcile::class, 'getChangedTitleDiffs', [['tags' => '{broken'], []], [], true];
        yield 'MediaTableService tag labels' => [\App\Web\Services\MediaTableService::class, 'withMediaManagerTagLabels', [['tags' => '{broken']], ['tags' => '{broken', 'tag_labels' => []], true];
        yield 'Cast CSV input' => [\App\Core\Utils\Cast::class, 'toListFromJsonOrCsv', ['{broken'], ['{broken'], false];
        yield 'TasksController options' => [\App\Web\Controllers\TasksController::class, 'decodeOptionsPayload', ['{broken', ['keep' => true]], ['keep' => true], false];
        yield 'TasksController literal path' => [\App\Web\Controllers\TasksController::class, 'normalizeTargetPathsInput', ['{broken'], ['{broken'], false];
        yield 'MetadataMergeService list presence' => [\App\Library\Merge\MetadataMergeService::class, 'jsonListIsNonEmpty', ['{broken', 'servarr', 's_genres', ['s_row_id' => 812]], false, true];
        yield 'MetadataMergeService genres' => [\App\Library\Merge\MetadataMergeService::class, 'normalizeGenresForCompare', ['{broken', 812], [], true];
        yield 'LibraryStatisticsCalculator genres' => [\App\Library\Statistics\LibraryStatisticsCalculator::class, 'decodeGenres', ['{broken', 812], [], true];
        yield 'IdleMemoryReleaser response' => [\App\Scheduling\IdleMemoryReleaser::class, 'readPayload', [['ok' => true, 'status' => 200, 'error' => null, 'body' => '{broken']], null, true];
        yield 'MkvMergeIdentifyProblem diagnostic' => [\App\MediaProcessing\Metadata\MkvMergeIdentifyProblem::class, 'fromOutput', ['{broken', 'fallback'], '{broken', false];
    }

    /**
     * @param class-string $class
     * @param list<mixed> $arguments
     */
    #[DataProvider('callers')]
    public function testTheCallerKeepsItsMalformedInputDecision(string $class, string $method, array $arguments, mixed $expected, bool $logged): void
    {
        $reflection = new \ReflectionClass($class);
        $logger = new SpyLogger();
        $subject = $reflection->newInstanceWithoutConstructor();
        if ($reflection->hasProperty('logger')) {
            $reflection->getProperty('logger')->setValue($subject, $logger);
        }
        if ($reflection->hasProperty('resultHandler')) {
            $reflection->getProperty('resultHandler')->setValue($subject, new ResultHandler($logger));
        }
        // A static method is called with no object, which PHP 8.6 asks for.
        $callee = $reflection->getMethod($method);
        self::assertSame($expected, $callee->invokeArgs($callee->isStatic() ? null : $subject, $arguments));
        if ($logged) {
            self::assertNotSame([], $logger->entries);
        }
    }

    public function testMalformedTagFiltersReturnAFailure(): void
    {
        $result = \App\Library\TitleTags\Sync\TagFilterSet::fromJson('{broken');
        self::assertTrue($result->isFailure());
        self::assertSame('Filters must be a JSON list.', $result->getMessage());
    }

    public function testMalformedKeptCustomRuleStaysLiteral(): void
    {
        $state = \App\Web\Services\TrackEditor\TrackCustomRuleFormMapper::state([
            ['id' => 'kept', 'enabled' => true, 'kept' => '{broken'],
        ]);
        self::assertSame('{broken', $state[0]['kept']);
    }

    public function testMalformedPreviewRequestUsesAnEmptyRequest(): void
    {
        $request = self::createStub(\App\Web\Http\Request::class);
        $request->method('getBodyParam')->willReturn('{broken');
        $class = new \ReflectionClass(\App\Web\Controllers\TrackEditorController::class);
        self::assertSame([], $class->getMethod('previewRequest')->invoke($class->newInstanceWithoutConstructor(), $request));
    }

    public function testMalformedJsonSettingIsAValidationFailure(): void
    {
        $class = new \ReflectionClass(\App\Web\Controllers\SettingsSaveController::class);
        $result = $class->getMethod('normalizeSettingValueForConfig')->invoke($class->newInstanceWithoutConstructor(), 'custom.key', '{broken', 'json');
        self::assertInstanceOf(Result::class, $result);
        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Invalid JSON setting value: Syntax error', $result->getMessage());
    }

    /** A child writes its progress while the parent reads it, so a torn reading logs at debug. */
    public function testATornProgressReadingIsNotAnError(): void
    {
        $file = $this->createTemporaryDirectory('torn-progress') . '/progress.json';
        file_put_contents($file, '{"done":3,"tot');
        foreach ([
            [\App\Library\Scanner\Parallel\LaneSupervisor::class, 'applyEvent', [[], '{"type":"adv', static function (): void {}], []],
        ] as [$class, $method, $arguments, $expected]) {
            $reflection = new \ReflectionClass($class);
            $logger = new SpyLogger();
            $subject = $reflection->newInstanceWithoutConstructor();
            $reflection->getProperty('logger')->setValue($subject, $logger);
            self::assertSame($expected, $reflection->getMethod($method)->invokeArgs($subject, $arguments), $class);
            self::assertCount(1, $logger->messagesAt(\App\Core\Models\LogLevel::Debug), $class);
            self::assertSame([], $logger->messagesAt(\App\Core\Models\LogLevel::Error), $class);
            self::assertSame([], $logger->messagesAt(\App\Core\Models\LogLevel::Warning), $class);
        }
    }
}
